<?php
declare(strict_types=1);

namespace Groen;

/** Szyfrowanie kopii: AES-256-GCM, klucz 32 bajty (base64 w sekrety.php: backup_klucz). Format: "GRB1" | nonce(12) | tag(16) | szyfrogram. */
final class Szyfr
{
    public static function klucz(Konfiguracja $kfg): string
    {
        $k = base64_decode($kfg->sekret('backup_klucz'), true);
        if ($k === false || strlen($k) !== 32) {
            throw new BladBlokujacy('Brak albo niepoprawny klucz kopii (sekrety.php: backup_klucz, 32 bajty w base64)');
        }
        return $k;
    }

    public static function szyfruj(string $dane, string $klucz): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $c = openssl_encrypt($dane, 'aes-256-gcm', $klucz, OPENSSL_RAW_DATA, $iv, $tag, 'GRB1', 16);
        if ($c === false) {
            throw new \RuntimeException('Szyfrowanie nieudane');
        }
        return 'GRB1' . $iv . $tag . $c;
    }

    public static function odszyfruj(string $blob, string $klucz): string
    {
        if (substr($blob, 0, 4) !== 'GRB1' || strlen($blob) < 32) {
            throw new BladBlokujacy('Kopia: nieznany format');
        }
        $p = openssl_decrypt(substr($blob, 32), 'aes-256-gcm', $klucz, OPENSSL_RAW_DATA, substr($blob, 4, 12), substr($blob, 16, 16), 'GRB1');
        if ($p === false) {
            throw new BladBlokujacy('Kopia: nie mozna odszyfrowac (zly klucz albo uszkodzony plik)');
        }
        return $p;
    }
}

interface CelKopii
{
    public function wyslij(string $nazwa, string $dane): void;
    public function pobierz(string $nazwa): ?string;
}

/** Cel: katalog (na serwerze tymczasowo albo zamontowany zasob). */
final class CelKatalog implements CelKopii
{
    public function __construct(private string $kat)
    {
    }

    public function wyslij(string $nazwa, string $dane): void
    {
        Pomocnicze::zapiszAtomowo(Pomocnicze::katalog($this->kat) . '/' . $nazwa, $dane);
    }

    public function pobierz(string $nazwa): ?string
    {
        $p = $this->kat . '/' . $nazwa;
        return is_file($p) ? (string) file_get_contents($p) : null;
    }
}

/** Cel: magazyn obiektow zgodny z S3 (AWS Signature V4, styl sciezki: endpoint/koszyk/klucz). */
final class CelS3 implements CelKopii
{
    public function __construct(private string $endpoint, private string $region, private string $koszyk, private string $prefiks, private string $idKlucza, private string $sekret)
    {
        if ($endpoint === '' || $koszyk === '' || $idKlucza === '' || $sekret === '') {
            throw new BladBlokujacy('Kopia S3: niepelna konfiguracja (endpoint, koszyk, klucze w sekrety.php)');
        }
    }

    public function wyslij(string $nazwa, string $dane): void
    {
        $r = $this->zadanie('PUT', $this->prefiks . $nazwa, $dane);
        if ($r['kod'] !== 200) {
            throw new BladBlokujacy("Kopia S3: wysylka $nazwa nieudana (HTTP {$r['kod']})");
        }
    }

    public function pobierz(string $nazwa): ?string
    {
        $r = $this->zadanie('GET', $this->prefiks . $nazwa, '');
        return $r['kod'] === 200 ? $r['tresc'] : null;
    }

    private function zadanie(string $metoda, string $klucz, string $dane): array
    {
        $u = parse_url(rtrim($this->endpoint, '/'));
        $host = $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
        $sciezka = '/' . $this->koszyk . '/' . implode('/', array_map('rawurlencode', explode('/', $klucz)));
        $teraz = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $naglowki = self::podpisz($metoda, $host, $sciezka, '', ['x-amz-content-sha256' => hash('sha256', $dane)], $dane, $this->region, $this->idKlucza, $this->sekret, $teraz);
        $h = [];
        foreach ($naglowki as $k => $v) {
            if ($k !== 'host') {
                $h[] = "$k: $v";
            }
        }
        $ch = curl_init(($u['scheme'] ?? 'https') . '://' . $host . $sciezka);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $metoda, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 120, CURLOPT_SSL_VERIFYPEER => true]);
        Pomocnicze::tls($ch);
        if ($metoda === 'PUT') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $dane);
        }
        $t = curl_exec($ch);
        $w = ['kod' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'tresc' => is_string($t) ? $t : ''];
        curl_close($ch);
        return $w;
    }

    /** AWS Signature V4 (zwraca naglowki z Authorization). Publiczna do testu wektorem AWS. */
    public static function podpisz(string $metoda, string $host, string $sciezka, string $zapytanie, array $dodatkowe, string $dane, string $region, string $id, string $sekret, \DateTimeImmutable $czas): array
    {
        $amz = $czas->format('Ymd\THis\Z');
        $dzien = $czas->format('Ymd');
        $h = array_change_key_case($dodatkowe + ['host' => $host, 'x-amz-date' => $amz], CASE_LOWER);
        $h['x-amz-content-sha256'] ??= hash('sha256', $dane);
        ksort($h);
        $kan = '';
        foreach ($h as $k => $v) {
            $kan .= $k . ':' . trim((string) $v) . "\n";
        }
        $podp = implode(';', array_keys($h));
        $zadanie = "$metoda\n$sciezka\n$zapytanie\n$kan\n$podp\n" . $h['x-amz-content-sha256'];
        $zakres = "$dzien/$region/s3/aws4_request";
        $doPodpisu = "AWS4-HMAC-SHA256\n$amz\n$zakres\n" . hash('sha256', $zadanie);
        $k = hash_hmac('sha256', $dzien, 'AWS4' . $sekret, true);
        $k = hash_hmac('sha256', $region, $k, true);
        $k = hash_hmac('sha256', 's3', $k, true);
        $k = hash_hmac('sha256', 'aws4_request', $k, true);
        $h['authorization'] = "AWS4-HMAC-SHA256 Credential=$id/$zakres, SignedHeaders=$podp, Signature=" . hash_hmac('sha256', $doPodpisu, $k);
        return $h;
    }
}

/** Kopia tygodniowa: tar.gz (archiwum, stan, logi, konfiguracja bez sekretow) -> AES-256-GCM -> cel. Odtwarzanie automatyczne. */
final class Backup
{
    public function __construct(private Konfiguracja $kfg, private CelKopii $cel, private Dziennik $dz)
    {
    }

    public static function cel(Konfiguracja $kfg): CelKopii
    {
        $b = $kfg->k['backup'];
        if ($b['cel'] === 's3') {
            return new CelS3($b['s3']['endpoint'], $b['s3']['region'], $b['s3']['koszyk'], $b['s3']['prefiks'], $kfg->sekret('s3_id_klucza'), $kfg->sekret('s3_sekret'));
        }
        return new CelKatalog(Konfiguracja::sciezka($kfg->katalogKonfiguracji, $b['katalog']));
    }

    /** Pliki do kopii: [sciezka wzgledna => tresc] (archiwum, stan, logi, konfiguracja bez sekretow). */
    private function pliki(): array
    {
        $w = [];
        foreach (['archiwum', 'stan', 'logi'] as $k) {
            $kat = $this->kfg->dane . '/' . $k;
            if (!is_dir($kat)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($kat, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                $wzgl = $k . '/' . str_replace('\\', '/', substr($f->getPathname(), strlen($kat) + 1));
                if (str_ends_with($f->getFilename(), '.lock') || str_contains($wzgl, '.lock.d/')) {
                    continue;
                }
                $w[$wzgl] = (string) file_get_contents($f->getPathname());
            }
        }
        $w['config/konfiguracja.json'] = (string) file_get_contents($this->kfg->plikKonfiguracji);
        return $w;
    }

    /** Format kopii: tar.gz (Phar) albo kontener GRK1 (JSON + gzip, wymaga tylko zlib) gdy Phar niedostepny lub wymuszony. */
    public function format(): string
    {
        $f = $this->kfg->k['backup']['format'] ?? 'auto';
        if ($f === 'kontener' || ($f === 'auto' && !class_exists('PharData'))) {
            return 'kontener';
        }
        return 'tar';
    }

    public function wykonaj(string $tydzien): array
    {
        $pliki = $this->pliki();
        if ($this->format() === 'kontener') {
            $dane = (string) gzencode(json_encode(['format' => 'GRK1', 'utworzono' => date('c'), 'pliki' => array_map('base64_encode', $pliki)], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 9);
            $nazwa = "groen5-ceny-kopia-" . ($this->kfg->srodowisko() === 'test' ? 'TEST-' : '') . "$tydzien.grk1.gz.enc";
        } else {
            $tmp = Pomocnicze::katalog($this->kfg->dane . '/tmp') . "/kopia-$tydzien-" . bin2hex(random_bytes(3)) . '.tar';
            $phar = new \PharData($tmp);
            foreach ($pliki as $wzgl => $tresc) {
                $phar->addFromString($wzgl, $tresc);
            }
            $phar->compress(\Phar::GZ);
            unset($phar);
            $gz = $tmp . '.gz';
            $dane = (string) file_get_contents($gz);
            @unlink($tmp);
            @unlink($gz);
            $nazwa = "groen5-ceny-kopia-" . ($this->kfg->srodowisko() === 'test' ? 'TEST-' : '') . "$tydzien.tar.gz.enc";
        }
        $szyfr = Szyfr::szyfruj($dane, Szyfr::klucz($this->kfg));
        $sha = hash('sha256', $szyfr);
        $this->cel->wyslij($nazwa, $szyfr);
        $spr = $this->cel->pobierz($nazwa);
        if ($spr === null || hash('sha256', $spr) !== $sha) {
            throw new BladBlokujacy("Kopia: kontrola po wysylce nieudana ($nazwa)");
        }
        Szyfr::odszyfruj($spr, Szyfr::klucz($this->kfg)); // kontrola odczytu kluczem
        $info = ['nazwa' => $nazwa, 'sha256' => $sha, 'bajtow' => strlen($szyfr), 'utworzono' => date('c'), 'srodowisko' => $this->kfg->srodowisko()];
        $this->cel->wyslij('najnowsza.json', Pomocnicze::json($info));
        $this->dz->info("Kopia $nazwa: " . strlen($szyfr) . ' B, SHA-256 ' . $sha);
        return $info;
    }

    /** Odtwarzanie: najnowsza kopia -> odszyfrowanie -> rozpakowanie do katalogu danych (musi byc pusty bez --wymus). */
    public function odtworz(bool $wymus = false): array
    {
        $info = json_decode((string) $this->cel->pobierz('najnowsza.json'), true);
        if (!$info) {
            throw new BladBlokujacy('Odtwarzanie: brak najnowsza.json w miejscu kopii');
        }
        $srodKopii = $info['srodowisko'] ?? 'produkcja';
        if ($srodKopii !== $this->kfg->srodowisko()) {
            throw new BladBlokujacy("Odtwarzanie: najnowsza kopia pochodzi ze srodowiska '$srodKopii', a konfiguracja to '" . $this->kfg->srodowisko() . "' (rozdzielenie test/produkcja)");
        }
        $blob = $this->cel->pobierz($info['nazwa']);
        if ($blob === null || hash('sha256', $blob) !== $info['sha256']) {
            throw new BladBlokujacy('Odtwarzanie: plik kopii brakujacy albo niezgodny SHA-256');
        }
        $dane = Szyfr::odszyfruj($blob, Szyfr::klucz($this->kfg));
        foreach (['archiwum', 'stan', 'logi'] as $k) {
            if (!$wymus && is_dir($this->kfg->dane . "/$k") && (glob($this->kfg->dane . "/$k/*") ?: []) !== []) {
                throw new BladBlokujacy("Odtwarzanie: katalog danych $k nie jest pusty (uzyj --wymus po sprawdzeniu)");
            }
        }
        $rozp = Pomocnicze::katalog($this->kfg->dane . '/tmp/odtw-' . bin2hex(random_bytes(3)));
        $rozpak = @gzdecode($dane);
        $kont = is_string($rozpak) && str_starts_with($rozpak, '{') ? json_decode($rozpak, true) : null;
        if (is_array($kont) && ($kont['format'] ?? '') === 'GRK1') {
            foreach ($kont['pliki'] as $wzgl => $b64) {
                if (str_contains($wzgl, '..')) {
                    throw new BladBlokujacy("Odtwarzanie: niedozwolona sciezka w kopii ($wzgl)");
                }
                $cel = "$rozp/$wzgl";
                Pomocnicze::katalog(dirname($cel));
                file_put_contents($cel, base64_decode($b64, true));
            }
        } else {
            if (!class_exists('PharData')) {
                throw new BladBlokujacy('Odtwarzanie: kopia w formacie tar.gz wymaga rozszerzenia Phar');
            }
            $tmp = Pomocnicze::katalog($this->kfg->dane . '/tmp') . '/odtw-' . bin2hex(random_bytes(3)) . '.tar.gz';
            file_put_contents($tmp, $dane);
            $phar = new \PharData($tmp);
            $phar->extractTo($rozp, null, true);
            unset($phar);
            @unlink($tmp);
        }
        foreach (['archiwum', 'stan', 'logi'] as $k) {
            if (is_dir("$rozp/$k")) {
                self::kopiuj("$rozp/$k", $this->kfg->dane . "/$k");
            }
        }
        $this->dz->info("Odtworzono kopie {$info['nazwa']} z {$info['utworzono']}");
        return $info;
    }

    private static function kopiuj(string $z, string $do): void
    {
        Pomocnicze::katalog($do);
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($z, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            $cel = $do . '/' . substr($f->getPathname(), strlen($z) + 1);
            if ($f->isDir()) {
                Pomocnicze::katalog($cel);
            } else {
                copy($f->getPathname(), $cel);
            }
        }
    }
}

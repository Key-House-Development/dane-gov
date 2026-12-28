<?php
declare(strict_types=1);

namespace Groen;

/** Dziennik przebiegow: logi/RRRR-MM.jsonl (jeden wiersz na przebieg) + wpisy biezace. */
final class Dziennik
{
    private array $wpisy = [];

    public function __construct(private string $katalog, private string $strefa)
    {
    }

    public function info(string $t): void
    {
        $this->wpisy[] = Pomocnicze::teraz($this->strefa)->format('H:i:s') . ' ' . $t;
    }

    public function wpisy(): array
    {
        return $this->wpisy;
    }

    public function zapiszPrzebieg(array $przebieg): void
    {
        $plik = Pomocnicze::katalog($this->katalog) . '/' . Pomocnicze::teraz($this->strefa)->format('Y-m') . '.jsonl';
        $przebieg['etapy'] = $this->wpisy;
        file_put_contents($plik, json_encode($przebieg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
    }

    /** Wszystkie przebiegi z ostatnich miesiecy (do raportu tygodniowego i kontroli dnia). */
    public function przebiegi(): array
    {
        $w = [];
        foreach (glob($this->katalog . '/*.jsonl') ?: [] as $p) {
            foreach (file($p, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
                $w[] = json_decode($l, true);
            }
        }
        return $w;
    }
}

/** Archiwum dzienne (niezmienne) z lancuchem skrotow manifestow. */
final class Archiwum
{
    public function __construct(private string $katalog)
    {
    }

    public function katalogPrzebiegu(string $data, string $znacznik): string
    {
        return Pomocnicze::katalog($this->katalog . '/' . substr($data, 0, 4) . "/$data/przebieg-$znacznik");
    }

    public function zapisz(string $kat, string $nazwa, string $tresc): string
    {
        $p = "$kat/$nazwa";
        Pomocnicze::zapiszNowy($p, $tresc);
        return $p;
    }

    /** Manifest: SHA-256 plikow przebiegu + skrot poprzedniego manifestu (lancuch). Po zapisie pliki 444. */
    public function zamknij(string $kat, array $info): void
    {
        $pliki = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($kat, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $wzgl = str_replace('\\', '/', substr($f->getPathname(), strlen($kat) + 1));
            $pliki[$wzgl] = Pomocnicze::sha256Pliku($f->getPathname());
        }
        ksort($pliki);
        $poprzedni = $this->ostatniManifest();
        $manifest = $info + ['pliki' => $pliki, 'poprzedni_manifest' => $poprzedni ? ['sciezka' => $poprzedni[0], 'sha256' => $poprzedni[1]] : null];
        $p = $this->zapisz($kat, 'manifest.json', Pomocnicze::json($manifest));
        foreach (array_keys($pliki) as $wzgl) {
            Pomocnicze::zablokuj("$kat/$wzgl");
        }
        Pomocnicze::zablokuj($p);
        Pomocnicze::zapiszAtomowo($this->katalog . '/ostatni-manifest.json', Pomocnicze::json(['sciezka' => $this->wzgledna($p), 'sha256' => Pomocnicze::sha256Pliku($p)]));
    }

    private function wzgledna(string $p): string
    {
        return str_replace('\\', '/', substr($p, strlen($this->katalog) + 1));
    }

    /** @return array{0:string,1:string}|null */
    public function ostatniManifest(): ?array
    {
        $o = Pomocnicze::czytajJson($this->katalog . '/ostatni-manifest.json');
        return $o ? [$o['sciezka'], $o['sha256']] : null;
    }

    /** Weryfikacja lancucha od ostatniego manifestu wstecz. @return string[] bledy */
    public function weryfikujLancuch(): array
    {
        $bledy = [];
        $o = $this->ostatniManifest();
        $n = 0;
        while ($o !== null && $n < 100000) {
            [$sciezka, $sha] = $o;
            $p = $this->katalog . '/' . $sciezka;
            if (!is_file($p)) {
                $bledy[] = "Brak manifestu $sciezka";
                break;
            }
            if (Pomocnicze::sha256Pliku($p) !== $sha) {
                $bledy[] = "Zmieniony manifest $sciezka";
            }
            $m = Pomocnicze::czytajJson($p);
            $kat = dirname($p);
            foreach ($m['pliki'] as $wzgl => $h) {
                if (!is_file("$kat/$wzgl")) {
                    $bledy[] = "Brak pliku $sciezka -> $wzgl";
                } elseif (Pomocnicze::sha256Pliku("$kat/$wzgl") !== $h) {
                    $bledy[] = "Zmieniony plik $sciezka -> $wzgl";
                }
            }
            $o = $m['poprzedni_manifest'] ? [$m['poprzedni_manifest']['sciezka'], $m['poprzedni_manifest']['sha256']] : null;
            $n++;
        }
        return $bledy;
    }

    /** Przebiegi opublikowane (z manifestow), od najstarszego. */
    public function opublikowane(): array
    {
        $w = [];
        foreach (glob($this->katalog . '/*/*/przebieg-*/manifest.json') ?: [] as $p) {
            $m = Pomocnicze::czytajJson($p);
            if (($m['wynik'] ?? '') === 'opublikowano') {
                $m['_katalog'] = dirname($p);
                $w[] = $m;
            }
        }
        usort($w, fn($a, $b) => strcmp($a['data'] . $a['znacznik'], $b['data'] . $b['znacznik']));
        return $w;
    }
}

/** Publikacja atomowa pary XML+MD5, kontrola po publikacji, przywracanie poprzedniej pary. */
final class Publikator
{
    public function __construct(private Konfiguracja $kfg, private string $katalogStanu, private Dziennik $dz)
    {
    }

    public function www(string $nazwa = ''): string
    {
        return $this->kfg->www . ($nazwa !== '' ? '/' . $nazwa : '');
    }

    public function opublikowanyXml(): string
    {
        $p = $this->www($this->kfg->k['publikacja']['plik_xml']);
        return is_file($p) ? (string) file_get_contents($p) : '';
    }

    /**
     * CSV dnia pod staly adres. Plik wskazany w opublikowanym XML jest niezmienny (inna tresc = blad).
     * Plik niewskazany w opublikowanym XML (pozostalosc po wycofanej publikacji) jest roboczy i moze zostac zastapiony.
     * @return bool true = zastapiono roboczy CSV inna trescia
     */
    public function publikujCsv(string $nazwa, string $tresc): bool
    {
        $kat = Pomocnicze::katalog($this->www($this->kfg->k['publikacja']['katalog_csv']));
        $p = "$kat/$nazwa";
        if (is_file($p)) {
            if (hash_file('sha256', $p) === hash('sha256', $tresc)) {
                return false;
            }
            if ($this->csvWOpublikowanymXml($nazwa)) {
                throw new BladBlokujacy("Opublikowany plik $nazwa ma inna tresc (zasob dnia jest niezmienny)");
            }
            @chmod($p, 0644);
            Pomocnicze::zapiszAtomowo($p, $tresc);
            $this->dz->info("Roboczy CSV $nazwa (z wycofanej publikacji) zastapiony aktualnymi danymi");
            return true;
        }
        Pomocnicze::zapiszAtomowo($p, $tresc);
        return false;
    }

    /** Czy opublikowany XML wskazuje plik CSV o tej nazwie (adres zasobu konczy sie na /katalog_csv/nazwa). */
    public function csvWOpublikowanymXml(string $nazwa): bool
    {
        $koniec = '/' . $this->kfg->k['publikacja']['katalog_csv'] . '/' . $nazwa;
        foreach (XmlBuilder::zasoby($this->opublikowanyXml()) as $z) {
            if (str_ends_with($z['url'], $koniec)) {
                return true;
            }
        }
        return false;
    }
    /** Atomowa podmiana: kopia poprzedniej pary w stan/poprzednia/, potem rename XML i MD5. */
    public function publikujPare(string $xml, string $md5): void
    {
        $nx = $this->kfg->k['publikacja']['plik_xml'];
        $nm = preg_replace('/\.xml$/', '', $nx) . '.md5';
        $kopia = Pomocnicze::katalog($this->katalogStanu . '/poprzednia');
        foreach ([$nx, $nm] as $n) {
            if (is_file($this->www($n))) {
                copy($this->www($n), "$kopia/$n");
            } elseif (is_file("$kopia/$n")) {
                unlink("$kopia/$n");
            }
        }
        $wer = Pomocnicze::katalog($this->www('.wersje/' . date('Ymd-His') . '-' . bin2hex(random_bytes(3))));
        file_put_contents("$wer/$nx", $xml);
        file_put_contents("$wer/$nm", $md5);
        if (!Pomocnicze::przenies("$wer/$nx", $this->www($nx)) || !Pomocnicze::przenies("$wer/$nm", $this->www($nm))) {
            $this->przywroc();
            throw new BladBlokujacy('Nie udala sie podmiana plikow XML/MD5 (przywrocono poprzednia pare)');
        }
        @rmdir($wer);
    }

    public function przywroc(): void
    {
        $nx = $this->kfg->k['publikacja']['plik_xml'];
        $nm = preg_replace('/\.xml$/', '', $nx) . '.md5';
        $kopia = $this->katalogStanu . '/poprzednia';
        $ok = true;
        foreach ([$nx, $nm] as $n) {
            if (is_file("$kopia/$n")) {
                copy("$kopia/$n", $this->www($n) . '.przywr');
                if (!Pomocnicze::przenies($this->www($n) . '.przywr', $this->www($n))) {
                    $ok = false;
                }
            } elseif (is_file($this->www($n))) {
                unlink($this->www($n)); // nie bylo poprzedniej pary: nie zostawiamy niepotwierdzonej
            }
        }
        $this->dz->info($ok ? 'Przywrocono poprzednia pare XML/MD5' : 'UWAGA: przywrocenie pary XML/MD5 nieudane (sprawdz katalog WWW)');
        if (!$ok) {
            throw new \RuntimeException('Przywrocenie poprzedniej pary XML/MD5 nieudane; katalog WWW wymaga kontroli (run.php --odtworz-www)');
        }
    }

    /**
     * Kontrola po publikacji (krok portalu: HEAD i Content-Type, MD5 z .md5 = MD5 pobranego XML, pliki CSV).
     * @return string[] bledy
     */
    public function kontrola(string $xmlOczek, array $csvUrl): array
    {
        $p = $this->kfg->k['publikacja'];
        $nx = $p['plik_xml'];
        $nm = preg_replace('/\.xml$/', '', $nx) . '.md5';
        $bledy = [];
        $oczekMd5 = md5($xmlOczek);
        if (!empty($p['kontrola_http'])) {
            // adres_kontroli: tylko testy lokalne (serwer HTTP); w produkcji pusty = baza_url (HTTPS)
            $baza = rtrim(($p['adres_kontroli'] ?? '') !== '' ? $p['adres_kontroli'] : $p['baza_url'], '/');
            $csvUrl = array_map(fn($u) => str_replace(rtrim($p['baza_url'], '/'), $baza, $u), $csvUrl);
            $h = self::http("$baza/$nx", true);
            if ($h['kod'] !== 200) {
                $bledy[] = "HEAD $nx: HTTP {$h['kod']}";
            } elseif (!preg_match('~(application|text)/xml~i', $h['typ'])) {
                $bledy[] = "Content-Type XML: \"{$h['typ']}\" (wymagane application/xml lub text/xml)";
            }
            $x = self::http("$baza/$nx");
            $m = self::http("$baza/$nm");
            if ($x['kod'] !== 200 || $m['kod'] !== 200) {
                $bledy[] = "GET XML/MD5: HTTP {$x['kod']}/{$m['kod']}";
            } else {
                if (md5($x['tresc']) !== $oczekMd5) {
                    $bledy[] = 'Pobrany XML rozny od opublikowanego lokalnie';
                }
                if (trim($m['tresc']) !== $oczekMd5 || $m['tresc'] !== $oczekMd5) {
                    $bledy[] = 'Plik MD5 online niezgodny (wymagane 32 male litery bez nowej linii)';
                }
            }
            foreach ($csvUrl as $u) {
                $c = self::http($u, true);
                if ($c['kod'] !== 200) {
                    $bledy[] = "CSV niedostepny: $u (HTTP {$c['kod']})";
                }
            }
        } else {
            if (md5((string) @file_get_contents($this->www($nx))) !== $oczekMd5 || (string) @file_get_contents($this->www($nm)) !== $oczekMd5) {
                $bledy[] = 'Kontrola lokalna: para XML/MD5 niezgodna';
            }
        }
        return $bledy;
    }

    /** @return array{kod:int,typ:string,tresc:string} */
    public static function http(string $url, bool $head = false): array
    {
        $ch = curl_init($url . (str_contains($url, '?') ? '&' : '?') . 'k=' . bin2hex(random_bytes(3)));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_NOBODY => $head, CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ['Cache-Control: no-cache'], CURLOPT_SSL_VERIFYPEER => true,
        ]);
        Pomocnicze::tls($ch);
        $t = curl_exec($ch);
        $w = ['kod' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'typ' => (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE), 'tresc' => is_string($t) ? $t : ''];
        curl_close($ch);
        return $w;
    }
}

/** Powiadomienia e-mail (metoda mail() hostingu) albo zapis do katalogu (testy). */
final class Powiadomienia
{
    public function __construct(private Konfiguracja $kfg, private string $katalogTestowy)
    {
    }

    public function wyslij(string $rodzaj, string $temat, string $tresc): bool
    {
        $p = $this->kfg->k['powiadomienia'];
        $prefiks = $this->kfg->srodowisko() === 'test' ? ($p['prefiks_tematu_test'] ?? '[GROEN ceny TEST]') : $p['prefiks_tematu'];
        $pelny = "$prefiks $rodzaj: $temat";
        if ($p['metoda'] === 'plik') {
            $kat = Pomocnicze::katalog($this->katalogTestowy);
            $nazwa = date('Ymd-His') . '-' . bin2hex(random_bytes(2)) . '-' . preg_replace('/[^A-Z]/', '', $rodzaj) . '.eml';
            file_put_contents("$kat/$nazwa", "To: {$p['odbiorca']}\r\nFrom: {$p['nadawca']}\r\nSubject: $pelny\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n$tresc");
            return true;
        }
        $naglowki = "From: {$p['nadawca']}\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: 8bit";
        return mail($p['odbiorca'], '=?UTF-8?B?' . base64_encode($pelny) . '?=', $tresc, $naglowki);
    }
}

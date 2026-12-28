<?php
declare(strict_types=1);

namespace Groen;

/**
 * Zrodlo danych CMS. Zwraca surowe odpowiedzi w formacie API Webflow v2:
 *  schemat_domy, schemat_historia (GET /collections/{id}), domy, historia (GET /collections/{id}/items/live, wszystkie strony).
 */
interface Zrodlo
{
    /** @return array{schemat_domy:array,schemat_historia:array,domy:array,historia:array} */
    public function pobierz(): array;
}

/** Webflow Data API v2, token witryny z zakresem CMS: tylko odczyt. Wylacznie zapytania GET. */
class ZrodloWebflow implements Zrodlo
{
    public function __construct(protected Konfiguracja $kfg, protected ?Dziennik $dz = null)
    {
    }

    public function pobierz(): array
    {
        $w = $this->kfg->k['webflow'];
        return [
            'schemat_domy' => $this->get("/collections/{$w['kolekcja_domy']}"),
            'schemat_historia' => $this->get("/collections/{$w['kolekcja_historia']}"),
            'domy' => $this->wszystkie($w['kolekcja_domy']),
            'historia' => $this->wszystkie($w['kolekcja_historia']),
        ];
    }

    protected function wszystkie(string $kolekcja): array
    {
        $items = [];
        $offset = 0;
        $total = null;
        do {
            $r = $this->get("/collections/$kolekcja/items/live?limit=100&offset=$offset");
            $strona = $r['items'] ?? [];
            $items = array_merge($items, $strona);
            $total = (int) ($r['pagination']['total'] ?? count($items));
            $offset += 100;
        } while (count($items) < $total && count($strona) > 0 && $offset < 10000);
        return ['items' => $items, 'pagination' => ['total' => $total]];
    }

    protected function get(string $sciezka): array
    {
        $w = $this->kfg->k['webflow'];
        $token = $this->kfg->sekret('webflow_token');
        if ($token === '') {
            throw new BladBlokujacy('Brak tokenu Webflow w config/sekrety.php (webflow_token)');
        }
        $url = rtrim($w['api'], '/') . $sciezka;
        $proby = max(1, (int) $w['proby']);
        $ostatni = '';
        for ($i = 1; $i <= $proby; $i++) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Accept: application/json'],
                CURLOPT_TIMEOUT => (int) $w['timeout_s'],
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_HEADER => true,
            ]);
            Pomocnicze::tls($ch);
            $odp = curl_exec($ch);
            $kod = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($odp !== false && $kod === 200) {
                return json_decode(substr((string) $odp, $hs), true, 512, JSON_THROW_ON_ERROR);
            }
            if ($kod === 401 || $kod === 403) {
                throw new BladBlokujacy("API Webflow: $kod (token niewazny albo bez uprawnien CMS: odczyt)");
            }
            $ostatni = $odp === false ? "blad polaczenia: $err" : "HTTP $kod";
            $this->dz?->info("API Webflow proba $i/$proby: $ostatni ($sciezka)");
            if ($i < $proby) {
                $czekaj = (int) $w['przerwa_s'];
                if ($kod === 429 && preg_match('/^retry-after:\s*(\d+)/mi', substr((string) $odp, 0, $hs), $m)) {
                    $czekaj = min(120, (int) $m[1]);
                }
                sleep($czekaj);
            }
        }
        throw new BladBlokujacy("API Webflow niedostepne po $proby probach: $ostatni");
    }
}

/** Wybor zrodla wg konfiguracji: zrodlo.typ = webflow (GROEN, domyslnie) | webflow-tekst (Lumina, token) | strona (Lumina, bez tokenu) | cennik (plik CSV). */
final class Zrodla
{
    public static function utworz(Konfiguracja $kfg, ?Dziennik $dz = null): Zrodlo
    {
        return match ($kfg->k['zrodlo']['typ'] ?? 'webflow') {
            'webflow' => new ZrodloWebflow($kfg, $dz),
            'webflow-tekst' => new ZrodloWebflowTekst($kfg, $dz),
            'strona' => new ZrodloStrona($kfg, $dz),
            'cennik' => new ZrodloCennik(Konfiguracja::sciezka($kfg->katalogKonfiguracji, $kfg->k['zrodlo']['plik'])),
            default => throw new BladBlokujacy('Konfiguracja: nieznane zrodlo.typ'),
        };
    }

    /** Wspolny format wyjsciowy (jak CMS GROEN): @param array $lokale [numer => [status, pow, cena|null, mp|null, historia => [[od, cena]]]] */
    public static function model(array $lokale, array $statusy): array
    {
        $opcje = array_map(fn($s) => ['id' => $s, 'name' => $s], array_keys($statusy));
        $pole = fn(string $s) => ['slug' => $s];
        $domy = $hist = [];
        foreach ($lokale as $nr => $l) {
            $nr = (string) $nr;
            $domy[] = ['id' => "l-$nr", 'isDraft' => false, 'isArchived' => false, 'fieldData' => ['kod' => $nr, 'numer' => $nr, 'budynek' => (int) $nr, 'status' => $l['status'], 'powierzchnia' => $l['pow'], 'cena-pomocnicza' => $l['cena'], 'mp' => $l['mp'] ?? null]];
            foreach ($l['historia'] as $i => [$od, $cena]) {
                $hist[] = ['id' => "h-$nr-$i", 'isDraft' => false, 'isArchived' => false, 'fieldData' => ['dom' => "l-$nr", 'cena' => $cena, 'data' => $od . 'T11:00:00.000Z']];
            }
        }
        return [
            'schemat_domy' => ['fields' => [$pole('kod'), $pole('numer'), $pole('budynek'), ['slug' => 'status', 'validations' => ['options' => $opcje]], $pole('powierzchnia'), $pole('cena-pomocnicza')]],
            'schemat_historia' => ['fields' => [$pole('dom'), $pole('cena'), $pole('data')]],
            'domy' => ['items' => $domy, 'pagination' => ['total' => count($domy)]],
            'historia' => ['items' => $hist, 'pagination' => ['total' => count($hist)]],
        ];
    }

    /** "505 000,00 zl" -> 505000; null = brak ceny; wyjatek = tekst nie do odczytania albo grosze. */
    public static function kwota(?string $t, string $opis): ?int
    {
        $s = preg_replace('/[\s\x{00A0}\x{202F}\x{2009}]+/u', '', (string) $t);
        if ($s === '') {
            return null;
        }
        if (!preg_match('/^(\d{1,3}(?:\.\d{3})+|\d+)(?:,(\d{1,2}))?(?:z\x{0142}|zl|PLN)?$/iu', $s, $m) || (int) ($m[2] ?? 0) !== 0) {
            throw new BladBlokujacy("$opis: nie mozna odczytac kwoty \"$t\" (oczekiwane np. 505 000,00 zl, bez groszy)");
        }
        return (int) str_replace('.', '', $m[1]);
    }

    public static function data(string $d, string $opis): string
    {
        foreach (['/^(\d{2})\.(\d{2})\.(\d{4})$/' => [3, 2, 1], '/^(\d{4})-(\d{2})-(\d{2})$/' => [1, 2, 3]] as $wz => [$r, $mc, $dz]) {
            if (preg_match($wz, trim($d), $m) && checkdate((int) $m[$mc], (int) $m[$dz], (int) $m[$r])) {
                return "$m[$r]-$m[$mc]-$m[$dz]";
            }
        }
        throw new BladBlokujacy("$opis: niepoprawna data \"$d\" (oczekiwane DD.MM.RRRR)");
    }
}

/**
 * Lumina: jedna kolekcja Webflow z polami TEKSTOWYMI. Cena obowiazujaca = ostatni wpis pola historii z data <= dzis.
 * Kontrola: cena na stronie musi byc rowna ostatniemu wpisowi historii (inaczej strona i raport podawalyby rozne ceny).
 */
final class ZrodloWebflowTekst extends ZrodloWebflow
{
    public function pobierz(): array
    {
        $w = $this->kfg->k['webflow'];
        return $this->przeksztalc($this->get("/collections/{$w['kolekcja_lokale']}"), $this->wszystkie($w['kolekcja_lokale']));
    }

    public function przeksztalc(array $schemat, array $lokale): array
    {
        $p = $this->kfg->k['webflow']['pola_lokale'];
        $statusy = $this->kfg->k['oferta']['statusy'];
        $pola = array_column($schemat['fields'] ?? [], null, 'slug');
        foreach ($p as $slug) {
            if (!isset($pola[$slug])) {
                throw new BladBlokujacy("Schemat CMS: brak pola $slug");
            }
        }
        $opcje = array_column($pola[$p['status']]['validations']['options'] ?? [], 'name', 'id');
        if (count($lokale['items']) !== (int) $lokale['pagination']['total']) {
            throw new BladBlokujacy('Zrodlo: niepelna lista lokali');
        }
        $w = [];
        foreach ($lokale['items'] as $it) {
            if (!empty($it['isDraft']) || !empty($it['isArchived'])) {
                continue;
            }
            $f = $it['fieldData'];
            $nr = trim((string) ($f[$p['numer']] ?? ''));
            if (isset($w[$nr])) {
                throw new BladBlokujacy("Lokal $nr: powtorzony numer");
            }
            $status = $opcje[(string) ($f[$p['status']] ?? '')] ?? '';
            $raportuj = ($statusy[$status] ?? '') === 'raportuj';
            $hist = [];
            if ($raportuj) {
                foreach (explode(';', (string) ($f[$p['historia']] ?? '')) as $cz) {
                    if (preg_match('/^\s*(\d{2}\.\d{2}\.\d{4})\s*:\s*(.+?)\s*$/u', $cz, $m)) {
                        $hist[] = [Zrodla::data($m[1], "Lokal $nr, historia cen"), Zrodla::kwota($m[2], "Lokal $nr, historia cen")];
                    } elseif (preg_match('/\d{3}/', $cz)) {
                        throw new BladBlokujacy("Lokal $nr: wpis historii cen nie do odczytania: \"" . trim($cz) . '"');
                    }
                }
            }
            $cena = $raportuj ? Zrodla::kwota($f[$p['cena']] ?? null, "Lokal $nr, cena na stronie") : null;
            if ($raportuj) {
                if ($cena === null || $hist === []) {
                    throw new BladBlokujacy("Lokal $nr ($status): brak ceny albo historii cen w Webflow");
                }
                $s = $hist;
                usort($s, fn($a, $b) => strcmp($a[0], $b[0]));
                if ($s[count($s) - 1][1] !== $cena) {
                    throw new BladBlokujacy("Lokal $nr: cena na stronie ($cena zl) rozni sie od ostatniego wpisu historii ({$s[count($s) - 1][1]} zl z {$s[count($s) - 1][0]}). Popraw w Webflow.");
                }
            }
            $pow = str_replace(',', '.', preg_replace('/[^\d,.]+/u', '', preg_replace('/m(\x{00B2}|2).*$/u', '', (string) ($f[$p['powierzchnia']] ?? ''))));
            $w[$nr] = ['status' => $status, 'pow' => $pow, 'cena' => $cena, 'mp' => $raportuj ? Zrodla::kwota($f[$p['miejsce_postojowe']] ?? null, "Lokal $nr, miejsce postojowe") : null, 'historia' => $hist];
        }
        ksort($w, SORT_NATURAL);
        return Zrodla::model($w, $statusy);
    }
}

/**
 * Lumina bez tokenu: dane z publicznej strony (atrybuty data-lm-lokal i data-lm-cena w HTML strony glownej).
 * Strona podaje status i powierzchnie wszystkich lokali, a ceny tylko dostepnych. Dla rezerwacji uzywana jest ostatnia znana cena
 * z pliku pamieci (stan/ceny-strony.json), uzupelnianego przy kazdym poprawnym odczycie.
 */
final class ZrodloStrona implements Zrodlo
{
    public function __construct(private Konfiguracja $kfg, private ?Dziennik $dz = null)
    {
    }

    public function pobierz(): array
    {
        return $this->przeksztalc($this->html());
    }

    public function plikPamieci(): string
    {
        return $this->kfg->dane . '/stan/ceny-strony.json';
    }

    public function przeksztalc(string $html): array
    {
        $d = new \DOMDocument();
        $bylo = libxml_use_internal_errors(true);
        $d->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($bylo);
        $xp = new \DOMXPath($d);
        $lokale = $ceny = [];
        foreach ($xp->query('//*[@data-lm-lokal]') as $e) {
            $nr = trim($e->getAttribute('data-lm-lokal'));
            if ($nr === '' || isset($lokale[$nr])) {
                throw new BladBlokujacy("Strona: pusty albo powtorzony numer lokalu \"$nr\"");
            }
            $lokale[$nr] = ['status' => trim($e->getAttribute('data-status')), 'pow' => $e->getAttribute('data-m2')];
        }
        foreach ($xp->query('//*[@data-lm-cena]') as $e) {
            $nr = trim($e->getAttribute('data-lm-cena'));
            if (!isset($lokale[$nr]) || isset($ceny[$nr])) {
                throw new BladBlokujacy("Strona: cena nieznanego albo powtorzonego lokalu \"$nr\"");
            }
            $ceny[$nr] = ['cena' => $e->getAttribute('data-cena'), 'hist' => $e->getAttribute('data-historia'), 'mp' => $e->getAttribute('data-mp')];
        }
        if ($lokale === []) {
            throw new BladBlokujacy('Strona: nie znaleziono lokali (zmieniony uklad strony?)');
        }
        $pamiec = Pomocnicze::czytajJson($this->plikPamieci());
        $statusy = $this->kfg->k['oferta']['statusy'];
        $p = $this->kfg->k['webflow']['pola_lokale'];
        $items = [];
        foreach ($lokale as $nr => $l) {
            $nr = (string) $nr;
            $c = $ceny[$nr] ?? null;
            if (($statusy[$l['status']] ?? '') === 'raportuj' && $c === null) {
                if ($l['status'] !== 'Rezerwacja') {
                    throw new BladBlokujacy("Lokal $nr ({$l['status']}): brak ceny na stronie");
                }
                $c = $pamiec[$nr] ?? throw new BladBlokujacy("Lokal $nr (Rezerwacja): strona nie podaje ceny i nie ma ostatniej znanej ceny");
                $this->dz?->info("Lokal $nr (Rezerwacja): ostatnia znana cena {$c['cena']}");
            }
            $items[] = ['id' => "s-$nr", 'fieldData' => [
                $p['numer'] => $nr, $p['status'] => $l['status'], $p['powierzchnia'] => $l['pow'],
                $p['cena'] => $c['cena'] ?? null, $p['historia'] => $c['hist'] ?? '', $p['miejsce_postojowe'] => $c['mp'] ?? null,
            ]];
        }
        $nazwy = array_unique(array_merge(array_keys($statusy), array_column($lokale, 'status')));
        $pola = array_map(fn($s) => $s === $p['status'] ? ['slug' => $s, 'validations' => ['options' => array_map(fn($n) => ['id' => $n, 'name' => $n], array_values($nazwy))]] : ['slug' => $s], array_values($p));
        $w = (new ZrodloWebflowTekst($this->kfg, $this->dz))->przeksztalc(['fields' => $pola], ['items' => $items, 'pagination' => ['total' => count($items)]]);
        $nowa = array_replace($pamiec, $ceny);
        ksort($nowa, SORT_NATURAL);
        if ($nowa !== $pamiec) {
            Pomocnicze::zapiszAtomowo($this->plikPamieci(), Pomocnicze::json($nowa));
        }
        return $w;
    }

    private function html(): string
    {
        $z = $this->kfg->k['zrodlo'];
        $w = $this->kfg->k['webflow'];
        $proby = max(1, (int) $w['proby']);
        $blad = '';
        for ($i = 1; $i <= $proby; $i++) {
            $ch = curl_init($z['url']);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => (int) $w['timeout_s'], CURLOPT_SSL_VERIFYPEER => true, CURLOPT_ENCODING => '', CURLOPT_USERAGENT => 'KeyHouse-automat-cen/1.4', CURLOPT_HTTPHEADER => ['Cache-Control: no-cache']]);
            Pomocnicze::tls($ch);
            $t = curl_exec($ch);
            $kod = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $blad = $t === false ? 'blad polaczenia: ' . curl_error($ch) : "HTTP $kod";
            curl_close($ch);
            if (is_string($t) && $kod === 200) {
                return $t;
            }
            if ($i < $proby) {
                sleep((int) $w['przerwa_s']);
            }
        }
        throw new BladBlokujacy("Strona niedostepna po $proby probach: $blad");
    }
}

/**
 * Wolka Zaleska: plik cennik.csv zmieniany recznie. Kolumny: lokal;status;powierzchnia;cena;od
 * Kazda zmiana ceny = NOWY wiersz na koncu (starych sie nie kasuje). Status i powierzchnia z ostatniego wiersza lokalu.
 */
final class ZrodloCennik implements Zrodlo
{
    public function __construct(private string $plik)
    {
    }

    public function pobierz(): array
    {
        $t = is_file($this->plik) ? (string) file_get_contents($this->plik) : '';
        if ($t === '') {
            throw new BladBlokujacy('Cennik: brak pliku albo plik pusty (' . basename($this->plik) . ')');
        }
        if (!mb_check_encoding($t, 'UTF-8')) {
            $t = (string) iconv('CP1250', 'UTF-8', $t); // zapis z Excela
        }
        $t = preg_replace('/^\x{FEFF}/u', '', $t);
        $w = [];
        $naglowek = null;
        foreach (preg_split('/\R/u', $t) as $i => $l) {
            if (trim($l) === '' || str_starts_with(ltrim($l), '#')) {
                continue;
            }
            $k = array_map('trim', str_getcsv($l, ';', '"', ''));
            if ($naglowek === null) {
                $naglowek = array_map('mb_strtolower', array_slice($k, 0, 5));
                if ($naglowek !== ['lokal', 'status', 'powierzchnia', 'cena', 'od']) {
                    throw new BladBlokujacy('Cennik: pierwszy wiersz musi brzmiec lokal;status;powierzchnia;cena;od');
                }
                continue;
            }
            $o = 'Cennik, wiersz ' . ($i + 1);
            if (count(array_filter($k, fn($x) => $x !== '')) < 3) {
                throw new BladBlokujacy("$o: za malo kolumn");
            }
            [$nr, $status, $pow, $cena, $od] = array_pad($k, 5, '');
            $nr = strtoupper($nr);
            $w[$nr] ??= ['historia' => [], 'mp' => null];
            $w[$nr]['status'] = $status;
            $w[$nr]['pow'] = str_replace(',', '.', $pow);
            if ($cena !== '' || $od !== '') {
                $w[$nr]['historia'][] = [Zrodla::data($od, $o), Zrodla::kwota($cena, $o) ?? throw new BladBlokujacy("$o: brak ceny")];
            }
        }
        if ($w === []) {
            throw new BladBlokujacy('Cennik: brak lokali');
        }
        foreach ($w as &$l) {
            $l['cena'] = null;
        }
        unset($l);
        ksort($w, SORT_NATURAL);
        return Zrodla::model($w, array_fill_keys(array_unique(array_merge(['Dostępny', 'Rezerwacja', 'Sprzedany'], array_column($w, 'status'))), true));
    }
}

/** Zrodlo z plikow JSON (testy i symulacje): katalog z schemat-domy.json, schemat-historia.json, domy.json, historia.json. */
final class ZrodloPliki implements Zrodlo
{
    public function __construct(private string $katalog)
    {
    }

    public function pobierz(): array
    {
        $w = [];
        foreach (['schemat_domy' => 'schemat-domy', 'schemat_historia' => 'schemat-historia', 'domy' => 'domy', 'historia' => 'historia'] as $k => $p) {
            $plik = "$this->katalog/$p.json";
            if (!is_file($plik)) {
                throw new BladBlokujacy("Zrodlo plikowe: brak $plik");
            }
            $w[$k] = Pomocnicze::czytajJson($plik);
        }
        return $w;
    }
}

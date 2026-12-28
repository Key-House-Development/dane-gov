<?php
declare(strict_types=1);

namespace Groen;

/** CSV dnia: 48 pol w ukladzie rozporzadzenia MC z 10.11.2026 (Dz.U. 2026 poz. 1489). */
final class CsvBuilder
{
    public const NAGLOWKI = [
        'Firma', 'Numer identyfikacji podatkowej (NIP)',
        'Województwo adresu siedziby albo głównego miejsca wykonywania działalności gospodarczej', 'Powiat adresu siedziby albo głównego miejsca wykonywania działalności gospodarczej', 'Gmina adresu siedziby albo głównego miejsca wykonywania działalności gospodarczej', 'Miejscowość adresu siedziby albo głównego miejsca wykonywania działalności gospodarczej', 'Ulica adresu siedziby albo głównego miejsca wykonywania działalności gospodarczej', 'Numer nieruchomości adresu siedziby albo głównego miejsca wykonywania działalności gospodarczej', 'Numer lokalu adresu siedziby albo głównego miejsca wykonywania działalności gospodarczej', 'Kod pocztowy adresu siedziby albo głównego miejsca wykonywania działalności gospodarczej',
        'Województwo adresu lokalu, w którym jest prowadzona sprzedaż', 'Powiat adresu lokalu, w którym jest prowadzona sprzedaż', 'Gmina adresu lokalu, w którym jest prowadzona sprzedaż', 'Miejscowość adresu lokalu, w którym jest prowadzona sprzedaż', 'Ulica adresu lokalu, w którym jest prowadzona sprzedaż', 'Numer nieruchomości adresu lokalu, w którym jest prowadzona sprzedaż', 'Numer lokalu adresu lokalu, w którym jest prowadzona sprzedaż', 'Kod pocztowy adresu lokalu, w którym jest prowadzona sprzedaż', 'Dodatkowe lokalizacje, w których jest prowadzona sprzedaż', 'Sposób kontaktu nabywcy z podmiotem obowiązanym',
        'Województwo lokalizacji przedsięwzięcia deweloperskiego lub zadania inwestycyjnego', 'Powiat lokalizacji przedsięwzięcia deweloperskiego lub zadania inwestycyjnego', 'Gmina lokalizacji przedsięwzięcia deweloperskiego lub zadania inwestycyjnego', 'Miejscowość lokalizacji przedsięwzięcia deweloperskiego lub zadania inwestycyjnego', 'Ulica lokalizacji przedsięwzięcia deweloperskiego lub zadania inwestycyjnego', 'Numer nieruchomości lokalizacji przedsięwzięcia deweloperskiego lub zadania inwestycyjnego', 'Kod pocztowy lokalizacji przedsięwzięcia deweloperskiego lub zadania inwestycyjnego', 'Długość geograficzna punktu określającego lokalizację przestrzenną przedsięwzięcia deweloperskiego lub zadania inwestycyjnego', 'Szerokość geograficzna punktu określającego lokalizację przestrzenną przedsięwzięcia deweloperskiego lub zadania inwestycyjnego',
        'Rodzaj nieruchomości', 'Identyfikator lokalu mieszkalnego albo domu jednorodzinnego', 'Cena 1 m2 powierzchni użytkowej lokalu mieszkalnego albo domu jednorodzinnego', 'Data i czas, od których obowiązuje cena 1 m2 powierzchni użytkowej lokalu mieszkalnego albo domu jednorodzinnego', 'Cena lokalu mieszkalnego albo domu jednorodzinnego lub ich części będących przedmiotem umowy', 'Data i czas, od których obowiązuje cena lokalu mieszkalnego albo domu jednorodzinnego lub ich części',
        'Rodzaj pomieszczenia przynależnego', 'Identyfikator pomieszczenia przynależnego', 'Cena pomieszczenia przynależnego', 'Data i czas, od których obowiązuje cena pomieszczenia przynależnego', 'Identyfikator lokalu mieszkalnego albo domu jednorodzinnego (pomieszczenie przynależne)',
        'Wyszczególnienie praw niezbędnych do korzystania z lokalu mieszkalnego albo domu jednorodzinnego', 'Wartość praw niezbędnych do korzystania z lokalu mieszkalnego albo domu jednorodzinnego', 'Data i czas, od których obowiązuje wartość praw niezbędnych do korzystania z lokalu mieszkalnego albo domu jednorodzinnego', 'Identyfikator lokalu mieszkalnego albo domu jednorodzinnego (prawo)',
        'Wyszczególnienie rodzaju innego świadczenia pieniężnego', 'Wartość innego świadczenia pieniężnego', 'Data i czas, od których obowiązuje wartość innego świadczenia pieniężnego', 'Identyfikator lokalu mieszkalnego albo domu jednorodzinnego (świadczenie)',
    ];

    public function __construct(private Konfiguracja $kfg)
    {
    }

    /** @return string tresc CSV (UTF-8 bez BOM, CRLF, separator ;) */
    public function buduj(array $domy): string
    {
        $k = $this->kfg->k;
        $b = $k['siedziba'];
        $c = $k['biuro_sprzedazy'];
        $d = $k['inwestycja'];
        $wsp = [
            $k['podmiot']['A1_firma'], $k['podmiot']['A2_nip'],
            $b['B1_wojewodztwo'], $b['B2_powiat'], $b['B3_gmina'], $b['B4_miejscowosc'], $b['B5_ulica'], $b['B6_numer_nieruchomosci'], $b['B7_numer_lokalu'], $b['B8_kod_pocztowy'],
            $c['C1_wojewodztwo'], $c['C2_powiat'], $c['C3_gmina'], $c['C4_miejscowosc'], $c['C5_ulica'], $c['C6_numer_nieruchomosci'], $c['C7_numer_lokalu'], $c['C8_kod_pocztowy'], $c['C9_dodatkowe_lokalizacje'], $c['C10_sposob_kontaktu'],
            $d['D1_wojewodztwo'], $d['D2_powiat'], $d['D3_gmina'], $d['D4_miejscowosc'], $d['D5_ulica'], $d['D6_numer_nieruchomosci'], $d['D7_kod_pocztowy'], $d['D8_dlugosc_geograficzna'], $d['D9_szerokosc_geograficzna'],
        ];
        $godz = $k['oferta']['godzina_obowiazywania'];
        $linie = [self::wiersz(self::NAGLOWKI)];
        foreach ($domy as $dom) {
            if ($dom['tryb'] === 'x') {
                // Sprzedany (decyzja D-11/D-30, wariant A): wszystkie pola dotyczace domu = X
                $e = ['X', 'X', 'X', 'X', 'X', 'X'];
            } else {
                $od = $dom['cena_od'] . ' ' . $godz;
                $e = [$k['oferta']['rodzaj_nieruchomosci'], $dom['numer'], $dom['cena_m2'], $od, Kwoty::zl($dom['cena']), $od];
            }
            $mp = $k['oferta']['miejsce_postojowe'] ?? null;
            $f = $mp !== null && $dom['tryb'] !== 'x'
                ? [$mp['rodzaj'], $mp['prefiks'] . $dom['numer'], Kwoty::zl((int) $mp['cena']), $mp['od'] . ' ' . $godz, $dom['numer']]
                : array_fill(0, 5, 'X');
            $linie[] = self::wiersz(array_merge($wsp, $e, $f, array_fill(0, 8, 'X')));
        }
        return implode("\r\n", $linie) . "\r\n";
    }

    public static function wiersz(array $pola): string
    {
        return implode(';', array_map(static function ($v): string {
            $s = (string) $v;
            if ($s === '') {
                $s = 'X';
            }
            return preg_match('/[;"\r\n]/', $s) ? '"' . str_replace('"', '""', $s) . '"' : $s;
        }, $pola));
    }

    /** Kontrola wyniku (spec. 3, CSV). */
    public static function sprawdz(string $csv, Wynik $w): void
    {
        $linie = explode("\r\n", rtrim($csv, "\r\n"));
        $nag = str_getcsv(array_shift($linie), ';', '"', '');
        if ($nag !== self::NAGLOWKI) {
            $w->b('CSV: naglowek niezgodny z 48 polami rozporzadzenia');
        }
        if (str_starts_with($csv, "\xEF\xBB\xBF")) {
            $w->b('CSV: plik zawiera BOM');
        }
        if (!mb_check_encoding($csv, 'UTF-8')) {
            $w->b('CSV: niepoprawne UTF-8');
        }
        foreach ($linie as $i => $l) {
            $p = str_getcsv($l, ';', '"', '');
            $nr = $i + 2;
            if (count($p) !== 48) {
                $w->b("CSV wiersz $nr: " . count($p) . ' pol zamiast 48');
                continue;
            }
            foreach ($p as $j => $v) {
                if ($v === '' || str_contains($v, 'DO_UZUPELNIENIA')) {
                    $w->b("CSV wiersz $nr, pole " . ($j + 1) . ': puste albo niewypelnione');
                }
            }
            $e = array_slice($p, 29, 6);
            if ($e === ['X', 'X', 'X', 'X', 'X', 'X']) {
                continue; // wiersz sprzedanego domu
            }
            if (!in_array($e[0], ['dom jednorodzinny', 'lokal mieszkalny'], true)) {
                $w->b("CSV wiersz $nr: E1 niedozwolona wartosc");
            }
            if (!preg_match('/^\d+\.\d{2}$/', $e[2]) || !preg_match('/^\d+\.\d{2}$/', $e[4])) {
                $w->b("CSV wiersz $nr: kwoty E3/E5 w formacie NNNN.NN");
            }
            foreach ([3, 5] as $k) {
                if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $e[$k])) {
                    $w->b("CSV wiersz $nr: data E" . ($k + 1) . ' w formacie RRRR-MM-DD GG:MM:SS');
                }
            }
            $f = array_slice($p, 35, 5);
            if ($f !== ['X', 'X', 'X', 'X', 'X'] && (!preg_match('/^\d+\.\d{2}$/', $f[2]) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $f[3]) || $f[4] !== $e[1])) {
                $w->b("CSV wiersz $nr: niepoprawne pola F (pomieszczenie przynalezne albo miejsce postojowe)");
            }
            if (!preg_match('/^-?\d{1,3}\.\d{6}$/', $p[27]) || !preg_match('/^-?\d{1,3}\.\d{6}$/', $p[28])) {
                $w->b("CSV wiersz $nr: wspolrzedne D8/D9");
            }
        }
    }
}

/** Rejestr publikacji: tylko dopisywanie, zapis atomowy. Kazdy dzien = jeden zasob o stalym extIdent i adresie. */
final class Rejestr
{
    public function __construct(private string $plik)
    {
    }

    public function wpisy(): array
    {
        return Pomocnicze::czytajJson($this->plik, []);
    }

    public function istnieje(): bool
    {
        return is_file($this->plik);
    }

    public function dzien(string $data): ?array
    {
        foreach ($this->wpisy() as $w) {
            if ($w['data'] === $data) {
                return $w;
            }
        }
        return null;
    }

    public function zapisz(array $wpisy): void
    {
        usort($wpisy, fn($a, $b) => strcmp($a['data'], $b['data']));
        Pomocnicze::zapiszAtomowo($this->plik, Pomocnicze::json(array_values($wpisy)));
    }
}

/** XML narastajacy wg instrukcji dane.gov.pl 1.0.6 (przestrzen urn:otwarte-dane:harvester:1.13). */
final class XmlBuilder
{
    private const USTAWA = 'art. 19b ust. 1 ustawy z dnia 20 maja 2021 r. o ochronie praw nabywcy lokalu mieszkalnego lub domu jednorodzinnego oraz Deweloperskim Funduszu Gwarancyjnym';

    public function __construct(private Konfiguracja $kfg)
    {
    }

    public function buduj(array $wpisy): string
    {
        $p = $this->kfg->k['publikacja'];
        $ns = $this->kfg->k['xsd']['przestrzen_nazw'];
        $firma = $p['firma_krotko'];
        $inw = $this->kfg->k['inwestycja']['nazwa'];
        $x = new \XMLWriter();
        $x->openMemory();
        $x->setIndent(true);
        $x->setIndentString('  ');
        $x->startDocument('1.0', 'utf-8');
        $x->startElementNs('ns2', 'datasets', $ns);
        $x->writeAttribute('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $lata = array_values(array_unique(array_map(fn($w) => substr($w['data'], 0, 4), $wpisy)));
        sort($lata);
        foreach ($lata as $rok) {
            $x->startElement('dataset');
            $x->writeAttribute('status', 'published');
            $x->writeElement('extIdent', $p['dataset_extident_lata'][$rok] ?? $p['dataset_extident_prefiks'] . $rok);
            $this->pl($x, 'title', "Ceny ofertowe mieszkań dewelopera $firma w $rok r.", "Offer prices of apartments of developer $firma in $rok.");
            $this->pl($x, 'description', "Zbiór danych zawiera informacje o cenach ofertowych mieszkań dewelopera $firma udostępniane zgodnie z " . self::USTAWA . '.', "The dataset contains information on offer prices of apartments of the developer $firma made available in accordance with " . self::USTAWA . '.');
            $x->writeElement('url', $p['dataset_url']);
            $x->writeElement('updateFrequency', 'daily');
            $this->flagi($x, false);
            $x->startElement('categories');
            $x->writeElement('category', $p['kategoria']);
            $x->endElement();
            $x->startElement('resources');
            foreach (array_filter($wpisy, fn($w) => str_starts_with($w['data'], $rok)) as $w) {
                $x->startElement('resource');
                $x->writeAttribute('status', 'published');
                $x->writeElement('extIdent', $w['extIdent']);
                $x->writeElement('url', $w['url']);
                $this->pl($x, 'title', "Ceny ofertowe mieszkań dewelopera $firma {$w['data']}", "Offer prices for developer's apartments $firma {$w['data']}");
                $this->pl($x, 'description', "Dane dotyczące cen ofertowych mieszkań dewelopera $firma ($inw) udostępnione {$w['data']} zgodnie z " . self::USTAWA . '.', "Data on offer prices of apartments of the developer $firma made available {$w['data']} in accordance with " . self::USTAWA . '.');
                $x->writeElement('availability', 'local');
                $x->writeElement('dataDate', $w['data']);
                $x->startElement('specialSigns');
                $x->writeElement('specialSign', 'X');
                $x->endElement();
                $this->flagi($x, true);
                $x->endElement();
            }
            $x->endElement();
            $x->startElement('tags');
            $x->startElement('tag');
            $x->writeAttribute('lang', 'pl');
            $x->text($p['tag']);
            $x->endElement();
            $x->endElement();
            $x->endElement();
        }
        $x->endElement();
        $x->endDocument();
        return $x->outputMemory();
    }

    private function pl(\XMLWriter $x, string $el, string $pl, string $en): void
    {
        $x->startElement($el);
        $x->writeElement('polish', $pl);
        $x->writeElement('english', $en);
        $x->endElement();
    }

    private function flagi(\XMLWriter $x, bool $zasob): void
    {
        $x->writeElement('hasDynamicData', 'false');
        $x->writeElement('hasHighValueData', 'true');
        $x->writeElement('hasHighValueDataFromEuropeanCommissionList', 'false');
        $x->writeElement('hasResearchData', 'false');
        if ($zasob) {
            $x->writeElement('containsProtectedData', 'false');
        }
    }

    /** extIdent zasobow w pliku XML (strażnik „brak kurczenia” i odtwarzanie rejestru). */
    public static function zasoby(string $xml): array
    {
        $d = new \DOMDocument();
        if ($xml === '' || !@$d->loadXML($xml)) {
            return [];
        }
        $w = [];
        foreach ($d->getElementsByTagName('resource') as $r) {
            $e = ['extIdent' => '', 'url' => '', 'data' => ''];
            foreach ($r->childNodes as $c) {
                if ($c->nodeName === 'extIdent') { $e['extIdent'] = trim($c->textContent); }
                if ($c->nodeName === 'url') { $e['url'] = trim($c->textContent); }
                if ($c->nodeName === 'dataDate') { $e['data'] = trim($c->textContent); }
            }
            $w[] = $e;
        }
        return $w;
    }
}

/** Walidacja XSD z aktualnym schematem dane.gov.pl (kopia awaryjna lokalnie, wykrywanie zmian). */
final class Xsd
{
    public function __construct(private Konfiguracja $kfg, private string $katalogStanu)
    {
    }

    /** @return string sciezka do pliku XSD uzytego w walidacji */
    public function aktualny(Wynik $w): string
    {
        $kat = Pomocnicze::katalog($this->katalogStanu . '/xsd');
        $plik = "$kat/otwarte_dane_latest.xsd";
        $url = $this->kfg->k['xsd']['url'];
        $tresc = self::pobierz($url);
        if ($tresc === null || !str_contains($tresc, 'schema')) {
            if (is_file($plik)) {
                $w->o("XSD: nie udalo sie pobrac aktualnego schematu ($url), uzyto kopii z ostatniego pobrania (" . date('Y-m-d', (int) filemtime($plik)) . ')');
                return $plik;
            }
            // ostatnie ogniwo: kopia dolaczona do automatu (sprawdzona 16.11.2026, identyczna z dane.gov.pl)
            $wbud = $this->kfg->katalogApp . '/zasoby/otwarte_dane_latest.xsd';
            $sha = trim((string) @file_get_contents($wbud . '.sha256'));
            if (is_file($wbud) && $sha !== '' && hash_file('sha256', $wbud) === $sha) {
                $w->o("XSD: nie udalo sie pobrac schematu ($url) i brak kopii z pobrania; uzyto kopii dolaczonej do automatu");
                return $wbud;
            }
            throw new BladBlokujacy("Nie mozna pobrac XSD ($url) i brak kopii lokalnej");
        }
        if (is_file($plik) && hash('sha256', $tresc) !== Pomocnicze::sha256Pliku($plik)) {
            $w->o('XSD: Ministerstwo zmienilo schemat (nowy skrot SHA-256). Walidacja nowa wersja; poprzednia zachowana w stan/xsd/');
            @copy($plik, "$kat/otwarte_dane_" . date('Ymd-His') . '.xsd');
        }
        if (!str_contains($tresc, $this->kfg->k['xsd']['przestrzen_nazw'])) {
            $w->b('XSD: zmieniona przestrzen nazw schematu (wymaga dostosowania generatora)');
        }
        Pomocnicze::zapiszAtomowo($plik, $tresc);
        return $plik;
    }

    public static function pobierz(string $url): ?string
    {
        if (str_starts_with($url, 'file://') || !preg_match('~^https?://~', $url)) {
            $p = str_starts_with($url, 'file://') ? substr($url, 7) : $url;
            return is_file($p) ? (string) file_get_contents($p) : null;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 30, CURLOPT_SSL_VERIFYPEER => true]);
        Pomocnicze::tls($ch);
        $t = curl_exec($ch);
        $kod = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ($t !== false && $kod === 200) ? (string) $t : null;
    }

    public static function waliduj(string $xml, string $plikXsd, Wynik $w): void
    {
        $d = new \DOMDocument();
        libxml_use_internal_errors(true);
        libxml_clear_errors();
        if (!$d->loadXML($xml) || !$d->schemaValidate($plikXsd)) {
            foreach (array_slice(libxml_get_errors(), 0, 10) as $e) {
                $w->b('XSD linia ' . $e->line . ': ' . trim($e->message));
            }
            if (!libxml_get_errors()) {
                $w->b('XSD: dokument niezgodny ze schematem');
            }
        }
        libxml_clear_errors();
    }
}

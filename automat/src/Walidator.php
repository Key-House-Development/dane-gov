<?php
declare(strict_types=1);

namespace Groen;

/** Wynik walidacji: bledy blokujace (B) i ostrzezenia (O). */
final class Wynik
{
    /** @var string[] */
    public array $bledy = [];
    /** @var string[] */
    public array $ostrzezenia = [];
    /** @var string[] */
    public array $informacje = [];

    public function b(string $t): void { $this->bledy[] = $t; }
    public function o(string $t): void { $this->ostrzezenia[] = $t; }
    public function i(string $t): void { $this->informacje[] = $t; }
    public function ok(): bool { return $this->bledy === []; }
}

/**
 * Mapowanie surowych danych CMS na model domow dla dnia D i walidacja (spec. v1.3 pkt 3 i 4).
 * Model domu: numer, kod, id, status, tryb (raportuj|x), pow, cena, cena_od, cena_m2, cena_pomocnicza.
 */
final class Walidator
{
    public function __construct(private Konfiguracja $kfg)
    {
    }

    /** Walidacja danych stalych (czesci A-D). */
    public function konfiguracja(Wynik $w): void
    {
        $k = $this->kfg->k;
        $pola = [
            'A1' => $k['podmiot']['A1_firma'], 'A2' => $k['podmiot']['A2_nip'],
            'B1' => $k['siedziba']['B1_wojewodztwo'], 'B2' => $k['siedziba']['B2_powiat'], 'B3' => $k['siedziba']['B3_gmina'], 'B4' => $k['siedziba']['B4_miejscowosc'],
            'B6' => $k['siedziba']['B6_numer_nieruchomosci'], 'B8' => $k['siedziba']['B8_kod_pocztowy'],
            'C1' => $k['biuro_sprzedazy']['C1_wojewodztwo'], 'C2' => $k['biuro_sprzedazy']['C2_powiat'], 'C3' => $k['biuro_sprzedazy']['C3_gmina'], 'C4' => $k['biuro_sprzedazy']['C4_miejscowosc'],
            'C6' => $k['biuro_sprzedazy']['C6_numer_nieruchomosci'], 'C8' => $k['biuro_sprzedazy']['C8_kod_pocztowy'], 'C10' => $k['biuro_sprzedazy']['C10_sposob_kontaktu'],
            'D1' => $k['inwestycja']['D1_wojewodztwo'], 'D2' => $k['inwestycja']['D2_powiat'], 'D3' => $k['inwestycja']['D3_gmina'], 'D4' => $k['inwestycja']['D4_miejscowosc'],
            'D6' => $k['inwestycja']['D6_numer_nieruchomosci'], 'D7' => $k['inwestycja']['D7_kod_pocztowy'],
            'D8' => $k['inwestycja']['D8_dlugosc_geograficzna'], 'D9' => $k['inwestycja']['D9_szerokosc_geograficzna'],
        ];
        foreach ($pola as $p => $v) {
            $v = trim((string) $v);
            if ($v === '' || $v === 'X' || str_starts_with($v, 'DO_UZUPELNIENIA')) {
                $w->b("Konfiguracja: brak wymaganego pola $p");
            }
        }
        $warunkowe = [
            'B5' => $k['siedziba']['B5_ulica'], 'B7' => $k['siedziba']['B7_numer_lokalu'],
            'C5' => $k['biuro_sprzedazy']['C5_ulica'], 'C7' => $k['biuro_sprzedazy']['C7_numer_lokalu'], 'C9' => $k['biuro_sprzedazy']['C9_dodatkowe_lokalizacje'],
            'D5' => $k['inwestycja']['D5_ulica'],
        ];
        foreach ($warunkowe as $p => $v) {
            $v = trim((string) $v);
            if ($v === '' || str_starts_with($v, 'DO_UZUPELNIENIA')) {
                $w->b("Konfiguracja: pole warunkowe $p musi miec wartosc albo X");
            }
        }
        if (!self::nipPoprawny((string) $pola['A2'])) {
            $w->b('Konfiguracja: A2 NIP niepoprawny (10 cyfr i suma kontrolna)');
        }
        foreach (['B8' => $pola['B8'], 'C8' => $pola['C8'], 'D7' => $pola['D7']] as $p => $v) {
            if (!preg_match('/^\d{2}-\d{3}$/', (string) $v)) {
                $w->b("Konfiguracja: $p kod pocztowy w formacie NN-NNN");
            }
        }
        $dl = (string) $pola['D8'];
        $sz = (string) $pola['D9'];
        if (!preg_match('/^-?\d{1,3}\.\d{6}$/', $dl) || !preg_match('/^-?\d{1,3}\.\d{6}$/', $sz)) {
            $w->b('Konfiguracja: D8/D9 stopnie dziesietne WGS-84 z 6 miejscami po przecinku');
        } else {
            if ((float) $dl < 14.0 || (float) $dl > 24.2 || (float) $sz < 49.0 || (float) $sz > 55.0) {
                $w->b('Konfiguracja: D8/D9 poza granicami Polski (zamienione dlugosc i szerokosc?)');
            }
            [$pSz, $pDl] = $k['inwestycja']['punkt_kontrolny_wsp'];
            if (self::km((float) $sz, (float) $dl, (float) $pSz, (float) $pDl) > (float) $k['inwestycja']['promien_kontrolny_km']) {
                $w->b('Konfiguracja: D8/D9 dalej niz promien kontrolny od inwestycji');
            }
        }
        foreach ($k as $sekcja => $wart) {
            if (in_array($sekcja, ['podmiot', 'siedziba', 'biuro_sprzedazy', 'inwestycja'], true)) {
                foreach ($wart as $p => $v) {
                    if (is_string($v) && preg_match('/[;"\r\n]/', $v)) {
                        $w->o("Konfiguracja: pole $p zawiera znak ; \" lub nowa linie (pole w cudzyslowie w CSV)");
                    }
                }
            }
        }
        $baza = (string) $k['publikacja']['baza_url'];
        if (!preg_match('~^https://~', $baza) || str_contains($baza, '.invalid')) {
            $w->b('Konfiguracja: adres publikacji (baza_url) musi zaczynac sie od https:// (wymog XSD dane.gov.pl)');
        }
    }

    /**
     * Mapowanie i walidacja zrodla dla dnia D.
     * @param array $zrodlo surowe dane (Zrodlo::pobierz)
     * @param string $data RRRR-MM-DD
     * @param array|null $wczoraj model z poprzedniej publikacji: [numer => ['status'=>..., 'cena'=>...]]
     * @return array<int,array> domy posortowane wg budynku i strony
     */
    public function domy(array $zrodlo, string $data, ?array $wczoraj, Wynik $w): array
    {
        $kw = $this->kfg->k['webflow'];
        $pd = $kw['pola_domy'];
        $ph = $kw['pola_historia'];
        $of = $this->kfg->k['oferta'];

        // 1. Schematy: wymagane pola i opcje statusu
        $opcje = [];
        foreach ([['schemat_domy', array_values($pd)], ['schemat_historia', array_values($ph)]] as [$s, $wym]) {
            $pola = [];
            foreach (($zrodlo[$s]['fields'] ?? []) as $f) {
                $pola[$f['slug']] = $f;
            }
            foreach ($wym as $slug) {
                if (!isset($pola[$slug])) {
                    $w->b("Schemat CMS ($s): brak pola $slug");
                }
            }
            if ($s === 'schemat_domy' && isset($pola[$pd['status']])) {
                foreach (($pola[$pd['status']]['validations']['options'] ?? []) as $o) {
                    $opcje[$o['id']] = $o['name'];
                }
            }
        }
        foreach ($opcje as $nazwa) {
            if (!array_key_exists($nazwa, $of['statusy'])) {
                $w->b("Schemat CMS: nieznana opcja statusu \"$nazwa\"");
            }
        }

        // 2. Komplet odpowiedzi
        foreach (['domy', 'historia'] as $s) {
            $n = count($zrodlo[$s]['items'] ?? []);
            $t = (int) ($zrodlo[$s]['pagination']['total'] ?? -1);
            if ($n !== $t) {
                $w->b("Zrodlo: $s pobrano $n z $t pozycji");
            }
        }
        if (!$w->ok()) {
            return [];
        }

        // 3. Domy
        [$minP, $maxP] = $of['zakres_powierzchni_m2'];
        $domy = [];
        $numery = [];
        $kody = [];
        foreach ($zrodlo['domy']['items'] as $it) {
            $fd = $it['fieldData'] ?? [];
            if (!empty($it['isDraft']) || !empty($it['isArchived'])) {
                continue; // tylko opublikowane (live)
            }
            $numer = trim((string) ($fd[$pd['numer']] ?? ''));
            $kod = trim((string) ($fd[$pd['kod']] ?? ''));
            if (!preg_match('/^\d{1,2}[AB]$/', $numer)) {
                $w->b("Dom {$it['id']}: numer domu \"$numer\" niezgodny z wzorcem (np. 1A)");
                continue;
            }
            if (isset($numery[$numer])) {
                $w->b("Dom $numer: powtorzony numer");
            }
            if ($kod === '' || isset($kody[$kod])) {
                $w->b("Dom $numer: brak albo powtorzony kod domu");
            }
            $numery[$numer] = true;
            $kody[$kod] = true;
            $statusId = (string) ($fd[$pd['status']] ?? '');
            $status = $opcje[$statusId] ?? null;
            if ($status === null) {
                $w->b("Dom $numer: brak albo nieznany status");
                continue;
            }
            $tryb = $of['statusy'][$status] ?? 'blokuj';
            if ($tryb === 'blokuj') {
                $w->b("Dom $numer: status \"$status\" blokuje publikacje calego raportu (decyzja D-29). Popraw status w CMS albo zmien decyzje.");
            }
            $powS = str_replace(',', '.', trim((string) ($fd[$pd['powierzchnia']] ?? '')));
            if (!preg_match('/^\d+(\.\d{1,2})?$/', $powS) || (float) $powS < $minP || (float) $powS > $maxP) {
                $w->b("Dom $numer: powierzchnia uzytkowa \"$powS\" niepoprawna (zakres $minP-$maxP m2)");
                continue;
            }
            $domy[$it['id']] = [
                'id' => $it['id'], 'numer' => $numer, 'kod' => $kod, 'budynek' => (int) ($fd[$pd['budynek']] ?? 0),
                'status' => $status, 'tryb' => $tryb, 'pow' => $powS,
                'cena_pomocnicza' => isset($fd[$pd['cena_pomocnicza']]) ? (int) $fd[$pd['cena_pomocnicza']] : null,
                'mp' => isset($fd['mp']) ? (int) $fd['mp'] : null,
                'ceny' => [],
            ];
            $mpk = $of['miejsce_postojowe'] ?? null;
            if ($mpk !== null && $tryb === 'raportuj' && isset($fd['mp']) && (int) $fd['mp'] !== (int) $mpk['cena']) {
                $w->b("Dom $numer: cena miejsca postojowego w CMS ({$fd['mp']}) rozna od konfiguracji ({$mpk['cena']}). Zmiana ceny wymaga wpisania nowej ceny i daty w konfiguracji.");
            }
        }
        $oczek = (int) $of['oczekiwana_liczba_domow'];
        if (count($domy) !== $oczek) {
            $w->b('Zrodlo: opublikowanych domow ' . count($domy) . ', oczekiwano ' . $oczek);
        }

        // 4. Historia cen
        [$minC, $maxC] = $of['zakres_ceny_zl'];
        foreach ($zrodlo['historia']['items'] as $it) {
            if (!empty($it['isDraft']) || !empty($it['isArchived'])) {
                continue;
            }
            $fd = $it['fieldData'] ?? [];
            $domId = (string) ($fd[$ph['dom']] ?? '');
            if (!isset($domy[$domId])) {
                $w->b("Historia cen {$it['id']}: wpis wskazuje nieistniejacy albo nieopublikowany dom");
                continue;
            }
            $cena = $fd[$ph['cena']] ?? null;
            if (!is_numeric($cena) || (int) $cena != $cena || (int) $cena < $minC || (int) $cena > $maxC) {
                $w->b("Dom {$domy[$domId]['numer']}: cena \"" . json_encode($cena) . "\" poza zakresem technicznym $minC-$maxC zl albo niecalkowita");
                continue;
            }
            $od = self::dataLokalna((string) ($fd[$ph['data']] ?? ''), $this->kfg->strefa());
            if ($od === null) {
                $w->b("Dom {$domy[$domId]['numer']}: niepoprawna data zmiany ceny");
                continue;
            }
            $domy[$domId]['ceny'][] = ['od' => $od, 'cena' => (int) $cena];
        }

        // 5. Cena obowiazujaca na D, cena za m2, kontrole wzgledem wczoraj
        $wynik = [];
        foreach ($domy as $d) {
            $obow = array_values(array_filter($d['ceny'], fn($c) => $c['od'] <= $data));
            usort($obow, fn($a, $b) => strcmp($a['od'], $b['od']));
            $poDacie = [];
            foreach ($d['ceny'] as $c) {
                $poDacie[$c['od']][$c['cena']] = true;
            }
            foreach ($poDacie as $od => $ceny) {
                if (count($ceny) > 1) {
                    $w->b("Dom {$d['numer']}: dwie rozne ceny z ta sama data $od");
                }
            }
            $ost = $obow ? $obow[count($obow) - 1] : null;
            $d['cena'] = $ost['cena'] ?? null;
            $d['cena_od'] = $ost['od'] ?? null;
            $d['cena_m2'] = null;
            if ($d['tryb'] === 'raportuj') {
                if ($ost === null) {
                    $w->b("Dom {$d['numer']} ({$d['status']}): brak ceny obowiazujacej na $data");
                } else {
                    $d['cena_m2'] = Kwoty::cenaM2($d['cena'], $d['pow']);
                    $il = Kwoty::iloczyn($d['cena_m2'], $d['pow']);
                    $w->i("Dom {$d['numer']}: cena {$d['cena']}.00, cena za m2 {$d['cena_m2']}, iloczyn $il (roznica " . Kwoty::roznica($il, $d['cena']) . ')');
                    if ($d['cena_pomocnicza'] !== null && $d['cena_pomocnicza'] !== $d['cena']) {
                        $przyszle = array_column(array_filter($d['ceny'], fn($c) => $c['od'] > $data), 'cena');
                        if (in_array($d['cena_pomocnicza'], $przyszle, true)) {
                            $w->i("Dom {$d['numer']}: pole pomocnicze Cena calkowita juz z przyszla cena ({$d['cena_pomocnicza']}); raport: {$d['cena']} do daty zmiany");
                        } else {
                            $w->o("Dom {$d['numer']}: pole pomocnicze Cena calkowita ({$d['cena_pomocnicza']}) rozne od ceny z Historii Cen ({$d['cena']}) obowiazujacej na $data");
                        }
                    }
                }
            }
            if ($wczoraj !== null && isset($wczoraj[$d['numer']]) && $wczoraj[$d['numer']]['status'] === 'Sprzedany' && $d['status'] !== 'Sprzedany') {
                $w->o("Dom {$d['numer']}: powrot ze statusu Sprzedany do {$d['status']}");
            }
            unset($d['ceny']);
            $wynik[] = $d;
        }
        if ($wczoraj !== null) {
            $dzis = array_column($wynik, null, 'numer');
            foreach ($wczoraj as $nr => $x) {
                if (!isset($dzis[$nr])) {
                    $w->b("Dom $nr: byl w raporcie z poprzedniej publikacji, a teraz brak go w opublikowanym CMS (usuniety albo cofniety z publikacji)");
                }
            }
        }
        usort($wynik, fn($a, $b) => [$a['budynek'], $a['numer']] <=> [$b['budynek'], $b['numer']]);
        return $wynik;
    }

    /** Data z pola DateTime Webflow (UTC) jako dzien kalendarzowy w strefie Europe/Warsaw. */
    public static function dataLokalna(string $iso, string $strefa): ?string
    {
        if ($iso === '') {
            return null;
        }
        try {
            $d = new \DateTimeImmutable($iso);
        } catch (\Exception) {
            return null;
        }
        return $d->setTimezone(new \DateTimeZone($strefa))->format('Y-m-d');
    }

    public static function nipPoprawny(string $nip): bool
    {
        if (!preg_match('/^\d{10}$/', $nip)) {
            return false;
        }
        $wagi = [6, 5, 7, 2, 3, 4, 5, 6, 7];
        $s = 0;
        foreach ($wagi as $i => $wg) {
            $s += $wg * (int) $nip[$i];
        }
        return $s % 11 === (int) $nip[9];
    }

    public static function km(float $a1, float $o1, float $a2, float $o2): float
    {
        $r = 6371.0;
        $dA = deg2rad($a2 - $a1);
        $dO = deg2rad($o2 - $o1);
        $h = sin($dA / 2) ** 2 + cos(deg2rad($a1)) * cos(deg2rad($a2)) * sin($dO / 2) ** 2;
        return 2 * $r * asin(min(1.0, sqrt($h)));
    }
}

/** Kwoty w groszach (bez bledow zmiennoprzecinkowych). */
final class Kwoty
{
    /** Cena za m2 = cena / powierzchnia, zaokraglenie polowkowe w gore do 0,01. Zwraca np. "15238.16". */
    public static function cenaM2(int $cenaZl, string $pow): string
    {
        $powSetne = self::setne($pow);
        // cena[gr] / pow = cenaZl*100 / (powSetne/100) = cenaZl*10000/powSetne [gr]
        $licznik = $cenaZl * 10000;
        $gr = intdiv($licznik, $powSetne);
        $reszta = $licznik % $powSetne;
        if ($reszta * 2 >= $powSetne) {
            $gr++;
        }
        return self::zGroszy($gr);
    }

    public static function iloczyn(string $cenaM2, string $pow): string
    {
        $gr = self::setne($cenaM2) * self::setne($pow); // grosze * setne m2
        $wynik = intdiv($gr, 100);
        if (($gr % 100) * 2 >= 100) {
            $wynik++;
        }
        return self::zGroszy($wynik);
    }

    public static function roznica(string $a, int $cenaZl): string
    {
        $r = self::setne($a) - $cenaZl * 100;
        return ($r < 0 ? '-' : '+') . self::zGroszy(abs($r));
    }

    public static function setne(string $v): int
    {
        if (!preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $v, $m)) {
            throw new \InvalidArgumentException("Niepoprawna liczba: $v");
        }
        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }

    public static function zGroszy(int $gr): string
    {
        return intdiv($gr, 100) . '.' . str_pad((string) ($gr % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function zl(int $cenaZl): string
    {
        return $cenaZl . '.00';
    }
}

<?php
declare(strict_types=1);

namespace Groen;

/**
 * Wspolne wejscie zadan dla hostingu, gdzie CRON wywoluje plik PHP jak zadanie WWW (home.pl: cron-HHMM.php w /public_html).
 * Logika raportowania bez zmian (Automat). Tu: straznik wywolan, limit czasu, warunki dnia tygodnia, odstep, dziennik wywolan.
 */
final class Wejscie
{
    /** Zadania harmonogramu. */
    public const ZADANIA = ['publikuj', 'ponow', 'kontrola', 'kopia-tygodniowa', 'raport-tygodniowy'];
    /** Zadania reczne (tylko z tymczasowego pliku CRON albo SSH); bez warunku dnia tygodnia. */
    public const RECZNE = ['weryfikuj-archiwum', 'odtworz-www', 'odtworz-z-kopii'];

    /**
     * Czy wywolanie moze uruchomic zadanie. Zasada: DOMYSLNA ODMOWA.
     * Dozwolone wylacznie:
     *   (1) wiersz polecen (SAPI cli: SSH albo CRON uruchamiajacy PHP CLI);
     *   (2) REMOTE_ADDR, ktory jednoczesnie: jest na liscie dozwolone_adresy, zostal POTWIERDZONY testem D5
     *       (werdykt "potwierdzony" i adres w "mozna_wpisac") i nie jest na liscie adresow zakazanych D5.
     * Puste REMOTE_ADDR poza wierszem polecen = odmowa. REMOTE_ADDR pochodzi z polaczenia TCP, nie z naglowkow.
     * User-Agent NIGDY nie jest dowodem pochodzenia (opcjonalny filtr user_agent_zawiera moze tylko dodatkowo ograniczyc).
     * @param array $d5 zawartosc app/config/diagnostyka-d5.json
     */
    public static function dozwolone(string $sapi, array $serwer, array $ustawienia, array $d5 = []): bool
    {
        return self::powodOdmowy($sapi, $serwer, $ustawienia, $d5) === null;
    }

    /** null = dozwolone; inaczej powod odmowy (do dziennika wywolan). */
    public static function powodOdmowy(string $sapi, array $serwer, array $ustawienia, array $d5 = []): ?string
    {
        if ($sapi === 'cli') {
            return null;
        }
        $adres = (string) ($serwer['REMOTE_ADDR'] ?? '');
        if ($adres === '') {
            return 'puste REMOTE_ADDR';
        }
        $zakazane = array_merge((array) ($d5['adresy_zakazane'] ?? []), (array) ($d5['adresy_zewnetrzne'] ?? []));
        if (in_array($adres, $zakazane, true)) {
            return 'adres zakazany przez D5';
        }
        if (!in_array($adres, (array) ($ustawienia['dozwolone_adresy'] ?? []), true)) {
            return 'adres spoza listy dozwolonych';
        }
        if (($d5['werdykt'] ?? '') !== 'potwierdzony' || !in_array($adres, (array) ($d5['mozna_wpisac'] ?? []), true)) {
            return 'adres niepotwierdzony testem D5';
        }
        $ua = (string) ($ustawienia['user_agent_zawiera'] ?? '');
        if ($ua !== '' && !str_contains((string) ($serwer['HTTP_USER_AGENT'] ?? ''), $ua)) {
            return 'User-Agent niezgodny z filtrem';
        }
        return null;
    }

    /**
     * Czy chwila $teraz miesci sie w oknie 0-10 min od godziny z nazwy pliku cron-HHMM.php (w jednej ze stref).
     * Okno NIE jest dowodem pochodzenia; sluzy tylko do odrzucenia wywolan na pewno niebedacych przebiegiem CRON.
     * @return string|null strefa, w ktorej godzina sie zgadza
     */
    public static function oknoCron(string $plik, int $teraz, array $strefy): ?string
    {
        if (!preg_match('~^cron-(\d{2})(\d{2})\.php$~', basename($plik), $m)) {
            return null;
        }
        $cel = (int) $m[1] * 60 + (int) $m[2];
        foreach (array_unique($strefy) as $z) {
            $d = (new \DateTimeImmutable('@' . $teraz))->setTimezone(new \DateTimeZone($z));
            if (((int) $d->format('G') * 60 + (int) $d->format('i') - $cel + 1440) % 1440 <= 10) {
                return $z;
            }
        }
        return null;
    }

    /**
     * Werdykt D5 dla pelnego przebiegu diagnostyki. Dowodem pochodzenia jest WYLACZNIE skutecznosc blokady Apache:
     * plik diagnostyczny zablokowany dla zadan HTTP (`Require all denied`; kontrola z serwera zwraca 403), a mimo to
     * wykonany = wykonanie nie przyszlo przez HTTP. User-Agent, godzina i naglowki nie sa dowodem.
     * @param array $f ['sapi', 'adres', 'w_oknie' (bool), 'blokada_kod' (int|null), 'inne_adresy' (string[] w +-15 min)]
     * @return array ['werdykt' => 'potwierdzony'|'cron_cli'|'cron_bez_adresu'|'niejednoznaczne', 'powod', 'mozna_wpisac' => string[]]
     */
    public static function werdyktD5(array $f): array
    {
        $w = fn(string $werdykt, string $powod, array $m = []) => ['werdykt' => $werdykt, 'powod' => $powod, 'mozna_wpisac' => $m];
        if (empty($f['w_oknie'])) {
            return $w('niejednoznaczne', 'wykonanie poza oknem godziny z nazwy pliku: to nie jest przebieg CRON');
        }
        if (($f['sapi'] ?? '') === 'cli') {
            return $w('cron_cli', 'CRON uruchamia PHP CLI: lista dozwolonych adresow jest zbedna, wywolania HTTP sa zawsze odrzucane');
        }
        if (($f['blokada_kod'] ?? null) !== 403) {
            return $w('niejednoznaczne', 'nie potwierdzono blokady HTTP pliku diagnostycznego (kontrola: ' . var_export($f['blokada_kod'] ?? null, true) . ', oczekiwane 403); bez niej nie da sie odroznic CRON od zwyklego zadania HTTP');
        }
        if (!empty($f['inne_adresy'])) {
            return $w('niejednoznaczne', 'w poblizu przebiegu plik wykonano z innych adresow: ' . implode(', ', (array) $f['inne_adresy']));
        }
        if ((string) ($f['adres'] ?? '') === '') {
            return $w('cron_bez_adresu', 'CRON omija HTTP, ale nie jest PHP CLI i nie ma adresu: domyslna odmowa zablokuje automat; wymagana decyzja');
        }
        return $w('potwierdzony', 'plik zablokowany dla HTTP (403), a mimo to wykonany w oknie CRON: wykonanie spoza HTTP z zewnatrz', [(string) $f['adres']]);
    }

    /**
     * Aktualizacja D5 po KAZDYM wykonaniu pliku diagnostycznego. Nigdy nie dodaje adresu do mozna_wpisac.
     * - adres wykonania poza oknem CRON, albo inny niz potwierdzony: na liste adresow zakazanych;
     * - inny adres w ciagu 15 min od potwierdzenia albo potwierdzony adres poza oknem: potwierdzenie uniewaznione.
     */
    public static function d5PoWywolaniu(array $d5, array $wpis): array
    {
        $adres = (string) ($wpis['adres'] ?? '');
        if (($wpis['sapi'] ?? '') === 'cli' || $adres === '') {
            return $d5;
        }
        $potw = ($d5['werdykt'] ?? '') === 'potwierdzony' ? (array) ($d5['mozna_wpisac'] ?? []) : [];
        $czasPotw = isset($d5['czas_unix']) ? (int) $d5['czas_unix'] : null;
        $blisko = $czasPotw !== null && abs((int) ($wpis['czas_unix'] ?? 0) - $czasPotw) <= 900;
        if ($potw !== [] && !in_array($adres, $potw, true) && $blisko) {
            $d5 = ['werdykt' => 'niejednoznaczne', 'powod' => "inny adres ($adres) wykonal plik w ciagu 15 min od potwierdzenia", 'mozna_wpisac' => []] + $d5;
        } elseif ($potw !== [] && in_array($adres, $potw, true) && empty($wpis['w_oknie'])) {
            $d5 = ['werdykt' => 'niejednoznaczne', 'powod' => "potwierdzony adres ($adres) wykonal plik poza oknem CRON", 'mozna_wpisac' => []] + $d5;
        }
        if (empty($wpis['w_oknie']) || ($potw !== [] && !in_array($adres, $potw, true))) {
            $d5['adresy_zakazane'] = array_values(array_unique(array_merge((array) ($d5['adresy_zakazane'] ?? []), [$adres])));
        }
        return $d5;
    }
    /** Dzien tygodnia ISO (1 = poniedzialek, 7 = niedziela) w strefie raportu. */
    public static function dzienTygodnia(Konfiguracja $kfg, ?\DateTimeImmutable $teraz = null): int
    {
        return (int) ($teraz ?? Pomocnicze::teraz($kfg->strefa()))->setTimezone(new \DateTimeZone($kfg->strefa()))->format('N');
    }

    /**
     * Uruchomienie zadania. Zwraca kod jak bin/run.php (0, 1, 2) albo -1 (odrzucono / pominieto).
     * @param array $opcje ['sapi' => ..., 'serwer' => $_SERVER, 'teraz' => DateTimeImmutable, 'zrodlo' => Zrodlo, 'data' => 'RRRR-MM-DD'] (testy)
     */
    public static function uruchom(string $plikKonfiguracji, string $zadanie, array $opcje = []): int
    {
        $start = microtime(true);
        $sapi = $opcje['sapi'] ?? PHP_SAPI;
        $serwer = $opcje['serwer'] ?? $_SERVER;
        $kfg = new Konfiguracja($plikKonfiguracji);
        $logi = Pomocnicze::katalog($kfg->dane . '/logi');
        Komunikat::$plik = "$logi/wejscie-komunikaty.log";
        $ust = $kfg->k['homepl'] ?? [];
        foreach ([$kfg->dane, ($kfg->k['backup']['cel'] ?? '') === 'katalog' ? Konfiguracja::sciezka($kfg->katalogKonfiguracji, $kfg->k['backup']['katalog']) : null] as $kat) {
            if ($kat !== null && is_dir($kat) && !is_file("$kat/index.html")) {
                @file_put_contents("$kat/index.html", '');
            }
        }
        $wpis = ['czas' => date('c'), 'zadanie' => $zadanie, 'sapi' => $sapi, 'adres' => (string) ($serwer['REMOTE_ADDR'] ?? ''), 'ua' => substr((string) ($serwer['HTTP_USER_AGENT'] ?? ''), 0, 120)];
        $zapisz = function (array $w) use ($logi, $start): void {
            $w['czas_s'] = round(microtime(true) - $start, 2);
            @file_put_contents("$logi/wejscie.jsonl", json_encode($w, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
        };
        if (!in_array($zadanie, self::ZADANIA, true) && !in_array($zadanie, self::RECZNE, true)) {
            $zapisz($wpis + ['wynik' => 'nieznane zadanie']);
            return -1;
        }
        // werdykt D5 (wspolny dla test i produkcji): adres HTTP musi byc potwierdzony; adresy zakazane zawsze odrzucane
        $d5 = Pomocnicze::czytajJson($kfg->katalogKonfiguracji . '/diagnostyka-d5.json', []);
        $powod = self::powodOdmowy($sapi, $serwer, $ust, is_array($d5) ? $d5 : []);
        if ($powod !== null) {
            $zapisz($wpis + ['wynik' => "odrzucono ($powod)"]);
            return -1;
        }
        // data inna niz biezaca (opcja z tymczasowego pliku CRON, test przed 20.11): tylko w srodowisku testowym, format RRRR-MM-DD
        if (isset($opcje['data']) && ($kfg->srodowisko() !== 'test' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $opcje['data'])) && !isset($opcje['zrodlo'])) {
            $zapisz($wpis + ['wynik' => 'odrzucono (opcja data dozwolona tylko w srodowisku test)']);
            return -1;
        }
        // ochrona przed zalewem wywolan (nie dotyczy wiersza polecen)
        $stanOdstepu = Pomocnicze::katalog($kfg->dane . '/stan') . "/wejscie-$zadanie.json";
        $odstep = (int) ($ust['min_odstep_s'] ?? 120);
        $ost = Pomocnicze::czytajJson($stanOdstepu, []);
        if ($sapi !== 'cli' && isset($ost['czas']) && time() - (int) $ost['czas'] < $odstep) {
            $zapisz($wpis + ['wynik' => "pominieto (odstep < {$odstep}s)"]);
            return -1;
        }
        Pomocnicze::zapiszAtomowo($stanOdstepu, json_encode(['czas' => time()]));
        if ($sapi !== 'cli') {
            @set_time_limit((int) ($ust['limit_czasu_s'] ?? 300));
            @ignore_user_abort(true);
        }
        $dzien = self::dzienTygodnia($kfg, $opcje['teraz'] ?? null);
        if ($zadanie === 'kopia-tygodniowa' && $dzien !== (int) ($ust['dzien_kopii'] ?? 7) && empty($opcje['wymus'])) {
            $zapisz($wpis + ['wynik' => 'pominieto (kopia tylko w dniu ' . ($ust['dzien_kopii'] ?? 7) . ')']);
            return -1;
        }
        if ($zadanie === 'raport-tygodniowy' && $dzien !== (int) ($ust['dzien_raportu'] ?? 1) && empty($opcje['wymus'])) {
            $zapisz($wpis + ['wynik' => 'pominieto (raport tylko w dniu ' . ($ust['dzien_raportu'] ?? 1) . ')']);
            return -1;
        }
        try {
            $a = new Automat($kfg, $opcje['zrodlo'] ?? null);
            $data = $opcje['data'] ?? null;
            $kod = match ($zadanie) {
                'publikuj' => $a->publikuj($data),
                'ponow' => $a->publikuj($data, true),
                'kontrola' => $a->kontrolaDnia($data),
                'kopia-tygodniowa' => $a->backupTygodniowy(),
                'raport-tygodniowy' => $a->raportTygodniowy($data),
                'weryfikuj-archiwum' => $a->weryfikujArchiwum(),
                'odtworz-www' => $a->odtworzWww(),
                'odtworz-z-kopii' => $a->odtworzZKopii(!empty($opcje['wymus'])),
            };
        } catch (\Throwable $e) {
            Komunikat::blad("Zadanie $zadanie: " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
            $kod = 2;
        }
        $zapisz($wpis + ['wynik' => "kod $kod"]);
        return $kod;
    }
}

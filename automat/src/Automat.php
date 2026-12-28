<?php
declare(strict_types=1);

namespace Groen;

/** Sterowanie przebiegami (spec. v1.3). Kody wyjscia: 0 = OK/bez zmian, 1 = zablokowano (powiadomienie), 2 = blad techniczny. */
final class Automat
{
    private Dziennik $dz;
    private Rejestr $rejestr;
    private Archiwum $archiwum;
    private Publikator $pub;
    private Powiadomienia $pow;
    private string $stan;

    public function __construct(private Konfiguracja $kfg, private ?Zrodlo $zrodlo = null)
    {
        $this->stan = Pomocnicze::katalog($kfg->dane . '/stan');
        $this->dz = new Dziennik($kfg->dane . '/logi', $kfg->strefa());
        $this->rejestr = new Rejestr($this->stan . '/rejestr.json');
        $this->archiwum = new Archiwum(Pomocnicze::katalog($kfg->dane . '/archiwum'));
        $this->pub = new Publikator($kfg, $this->stan, $this->dz);
        $this->pow = new Powiadomienia($kfg, $kfg->dane . '/poczta-testowa');
        $this->zrodlo ??= Zrodla::utworz($kfg, $this->dz);
    }

    public function dzis(): string
    {
        return Pomocnicze::teraz($this->kfg->strefa())->format('Y-m-d');
    }

    private function zablokujPrzebieg(callable $f): int
    {
        $b = new Blokada($this->stan . '/run.lock');
        if (!$b->zdobadz()) {
            Komunikat::blad('Inny przebieg trwa (blokada stan/run.lock.d)');
            return 0;
        }
        try {
            return $f();
        } finally {
            $b->zwolnij();
        }
    }

    private function nazwyPlikow(string $data): array
    {
        $p = $this->kfg->k['publikacja'];
        $csv = "{$p['prefiks_csv']}-$data.csv";
        return [
            'csv' => $csv,
            'csv_url' => rtrim($p['baza_url'], '/') . '/' . $p['katalog_csv'] . '/' . $csv,
            'ext' => $p['resource_extident_prefiks'] . str_replace('-', '', $data),
        ];
    }

    /** Czy dzien D jest opublikowany i para online/lokalna jest spojna z rejestrem. */
    public function opublikowany(string $data): bool
    {
        if ($this->rejestr->dzien($data) === null) {
            return false;
        }
        $xml = $this->pub->opublikowanyXml();
        $md5 = (string) @file_get_contents($this->kfg->www . '/' . preg_replace('/\.xml$/', '.md5', $this->kfg->k['publikacja']['plik_xml']));
        return $xml !== '' && md5($xml) === $md5 && in_array($this->nazwyPlikow($data)['ext'], array_column(XmlBuilder::zasoby($xml), 'extIdent'), true);
    }

    // ------------------------------------------------------------------ publikacja dzienna

    public function publikuj(?string $data = null, bool $tylkoJesliBrak = false): int
    {
        return $this->zablokujPrzebieg(fn() => $this->publikujWewn($data ?? $this->dzis(), $tylkoJesliBrak));
    }

    private function publikujWewn(string $data, bool $tylkoJesliBrak): int
    {
        if ($tylkoJesliBrak && $this->opublikowany($data)) {
            return 0;
        }
        $start = Pomocnicze::teraz($this->kfg->strefa());
        $znacznik = $start->format('His') . '-' . bin2hex(random_bytes(2));
        $kat = $this->archiwum->katalogPrzebiegu($data, $znacznik);
        $w = new Wynik();
        $wynik = 'zablokowano';
        $domy = [];
        $md5 = '';
        $zasobow = 0;
        $poprzedni = Pomocnicze::czytajJson($this->stan . '/ostatni-wynik.json');
        try {
            $this->dz->info("Przebieg dla dnia $data (" . ($tylkoJesliBrak ? 'ponowienie' : 'glowny') . ')');
            $this->odtworzRejestrJesliBrak($w);
            $wal = new Walidator($this->kfg);
            $wal->konfiguracja($w);
            $zr = $this->zrodlo->pobierz();
            foreach ($zr as $k => $v) {
                $this->archiwum->zapisz(Pomocnicze::katalog("$kat/zrodlo"), "$k.json", Pomocnicze::json($v));
            }
            $this->dz->info('Pobrano CMS: domy ' . count($zr['domy']['items'] ?? []) . ', historia cen ' . count($zr['historia']['items'] ?? []));
            $op = Pomocnicze::czytajJson($this->stan . '/ostatnia-publikacja.json');
            $wczoraj = $op['domy'] ?? null;
            $domy = $wal->domy($zr, $data, $wczoraj, $w);
            if (!$w->ok()) {
                throw new BladBlokujacy('Walidacja danych');
            }
            $csv = (new CsvBuilder($this->kfg))->buduj($domy);
            CsvBuilder::sprawdz($csv, $w);
            if (!$w->ok()) {
                throw new BladBlokujacy('Kontrola CSV');
            }
            $n = $this->nazwyPlikow($data);
            $shaCsv = hash('sha256', $csv);
            $wpisy = $this->rejestr->wpisy();
            $ist = $this->rejestr->dzien($data);
            if ($ist !== null && $ist['sha256_csv'] !== $shaCsv) {
                $w->b("Dzien $data jest juz opublikowany z inna trescia CSV. Zmiany z CMS wejda do raportu nastepnego dnia; korekta biezacego dnia wymaga decyzji czlowieka.");
                throw new BladBlokujacy('Zakaz nadpisania dnia');
            }
            if ($ist === null) {
                $wpisy[] = ['data' => $data, 'extIdent' => $n['ext'], 'url' => $n['csv_url'], 'plik' => $n['csv'], 'md5_csv' => md5($csv), 'sha256_csv' => $shaCsv, 'domow' => count($domy), 'opublikowano' => $start->format('c')];
            }
            usort($wpisy, fn($a, $b) => strcmp($a['data'], $b['data']));
            $xml = (new XmlBuilder($this->kfg))->buduj($wpisy);
            $xsd = (new Xsd($this->kfg, $this->stan))->aktualny($w);
            Xsd::waliduj($xml, $xsd, $w);
            $teraz = array_column(XmlBuilder::zasoby($xml), 'extIdent');
            foreach (XmlBuilder::zasoby($this->pub->opublikowanyXml()) as $z) {
                if (!in_array($z['extIdent'], $teraz, true)) {
                    $w->b("Straznik: nowy XML nie zawiera opublikowanego zasobu {$z['extIdent']} (portal by go usunal)");
                }
            }
            foreach ($teraz as $e) {
                if (strlen($e) > 36) {
                    $w->b("XML: extIdent $e dluzszy niz 36 znakow");
                }
            }
            if (count(array_unique($teraz)) !== count($teraz)) {
                $w->b('XML: powtorzony extIdent');
            }
            $zasobow = count($teraz);
            if ($zasobow >= (int) $this->kfg->k['publikacja']['maks_zasobow_ostrzezenie']) {
                $w->o("Zasobow w zrodle XML: $zasobow (limit rekomendowany 1000; czas na wniosek o nowe zrodlo)");
            }
            if (!$w->ok()) {
                throw new BladBlokujacy('Kontrola XML');
            }
            $md5 = md5($xml);
            $kw = Pomocnicze::katalog("$kat/wynik");
            $this->archiwum->zapisz($kw, $n['csv'], $csv);
            $this->archiwum->zapisz($kw, $this->kfg->k['publikacja']['plik_xml'], $xml);
            $this->archiwum->zapisz($kw, preg_replace('/\.xml$/', '.md5', $this->kfg->k['publikacja']['plik_xml']), $md5);

            if ($ist !== null && md5($this->pub->opublikowanyXml()) === $md5) {
                $wynik = 'bez-zmian';
                $this->dz->info('Dzien juz opublikowany, tresc identyczna');
            } else {
                if ($this->pub->publikujCsv($n['csv'], $csv)) {
                    $w->o("Plik {$n['csv']} z wczesniejszej, wycofanej proby zastapiony aktualnymi danymi CMS (poprzednia wersja w archiwum przebiegu)");
                }
                $this->pub->publikujPare($xml, $md5);
                $this->dz->info("Opublikowano pare XML/MD5 ($md5), zasobow $zasobow");
                $bl = $this->pub->kontrola($xml, [$n['csv_url']]);
                if ($bl) {
                    foreach ($bl as $b) {
                        $w->b("Kontrola po publikacji: $b");
                    }
                    $this->pub->przywroc();
                    $wynik = 'wycofano';
                    throw new BladBlokujacy('Kontrola po publikacji');
                }
                $this->rejestr->zapisz($wpisy);
                $wynik = 'opublikowano';
            }
            $podsum = [];
            foreach ($domy as $d) {
                $podsum[$d['numer']] = ['status' => $d['status'], 'cena' => $d['cena'], 'cena_od' => $d['cena_od']];
            }
            Pomocnicze::zapiszAtomowo($this->stan . '/ostatnia-publikacja.json', Pomocnicze::json(['data' => $data, 'md5_xml' => $md5, 'zasobow' => $zasobow, 'domy' => $podsum]));
            Pomocnicze::zapiszAtomowo($this->kfg->www . '/' . ($this->kfg->k['publikacja']['plik_status'] ?? 'status.json'), Pomocnicze::json(['ostatnia_publikacja' => $data, 'czas' => $start->format('c'), 'zasobow' => $zasobow, 'wersja_automatu' => $this->kfg->k['wersja_automatu']]));
            $kod = 0;
        } catch (BladBlokujacy $e) {
            if ($w->ok()) {
                $w->b($e->getMessage());
            }
            $kod = 1;
        } catch (\Throwable $e) {
            $w->b('Blad techniczny: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
            $kod = 2;
            if ($wynik === 'zablokowano') {
                $wynik = 'blad-techniczny';
            }
        }
        $podsumDomy = [];
        foreach ($domy as $d) {
            $podsumDomy[$d['numer']] = ['status' => $d['status'], 'cena' => $d['cena'], 'cena_od' => $d['cena_od']];
        }
        try {
            $this->archiwum->zapisz($kat, 'walidacja.json', Pomocnicze::json(['bledy' => $w->bledy, 'ostrzezenia' => $w->ostrzezenia, 'informacje' => $w->informacje]));
            $this->archiwum->zamknij($kat, ['data' => $data, 'znacznik' => $znacznik, 'wynik' => $wynik, 'md5_xml' => $md5, 'zasobow' => $zasobow, 'domy' => $podsumDomy, 'wersja_automatu' => $this->kfg->k['wersja_automatu']]);
        } catch (\Throwable $e) {
            $w->b('Archiwum: ' . $e->getMessage());
            $kod = max($kod, 2);
        }
        $this->dz->zapiszPrzebieg(['data' => $data, 'start' => $start->format('c'), 'koniec' => Pomocnicze::teraz($this->kfg->strefa())->format('c'), 'tryb' => $tylkoJesliBrak ? 'ponowienie' : 'glowny', 'wynik' => $wynik, 'bledy' => $w->bledy, 'ostrzezenia' => $w->ostrzezenia, 'zasobow' => $zasobow, 'md5_xml' => $md5, 'archiwum' => basename(dirname($kat)) . '/' . basename($kat)]);
        Pomocnicze::zapiszAtomowo($this->stan . '/ostatni-wynik.json', Pomocnicze::json(['data' => $data, 'wynik' => $wynik, 'kod' => $kod]));
        $this->powiadom($data, $wynik, $w, $poprzedni);
        return $kod;
    }

    private function powiadom(string $data, string $wynik, Wynik $w, ?array $poprzedni): void
    {
        if (!$w->ok()) {
            $t = "Publikacja raportu za $data: $wynik.\n\nOpublikowana pozostaje poprzednia prawidlowa para XML/MD5.\n\nBledy:\n- " . implode("\n- ", $w->bledy);
            if ($w->ostrzezenia) {
                $t .= "\n\nOstrzezenia:\n- " . implode("\n- ", $w->ostrzezenia);
            }
            $t .= "\n\nAutomat ponowi probe o 06:30, 12:30 i 18:30 (jesli dzien nie bedzie opublikowany).";
            $this->pow->wyslij('BLAD', "raport $data nieopublikowany", $t);
            return;
        }
        if ($w->ostrzezenia) {
            $this->pow->wyslij('OSTRZEZENIE', "raport $data ($wynik)", "Raport za $data: $wynik.\n\nOstrzezenia:\n- " . implode("\n- ", $w->ostrzezenia));
        }
        if ($poprzedni && ($poprzedni['kod'] ?? 0) !== 0) {
            $this->pow->wyslij('NAPRAWIONO', "raport $data opublikowany", "Po wczesniejszym bledzie ({$poprzedni['data']}: {$poprzedni['wynik']}) raport za $data zostal opublikowany.");
        }
    }

    /** Utrata rejestru: odtworzenie z opublikowanego XML (nigdy pusty rejestr przy opublikowanych zasobach). */
    private function odtworzRejestrJesliBrak(Wynik $w): void
    {
        if ($this->rejestr->istnieje()) {
            return;
        }
        $zas = XmlBuilder::zasoby($this->pub->opublikowanyXml());
        if (!$zas) {
            return;
        }
        $wpisy = [];
        foreach ($zas as $z) {
            $plik = basename(parse_url($z['url'], PHP_URL_PATH) ?: '');
            $lok = $this->kfg->www . '/' . $this->kfg->k['publikacja']['katalog_csv'] . '/' . $plik;
            if (!is_file($lok)) {
                throw new BladBlokujacy("Odtwarzanie rejestru: brak pliku $plik w katalogu WWW");
            }
            $wpisy[] = ['data' => $z['data'], 'extIdent' => $z['extIdent'], 'url' => $z['url'], 'plik' => $plik, 'md5_csv' => md5_file($lok), 'sha256_csv' => hash_file('sha256', $lok), 'domow' => null, 'opublikowano' => null, 'odtworzono' => date('c')];
        }
        $this->rejestr->zapisz($wpisy);
        $w->o('Rejestr publikacji odtworzono z opublikowanego XML (' . count($wpisy) . ' zasobow)');
    }

    // ------------------------------------------------------------------ kontrola, raport, kopia, odtwarzanie

    public function kontrolaDnia(?string $data = null): int
    {
        $data ??= $this->dzis();
        if ($this->opublikowany($data)) {
            return 0;
        }
        $ost = array_filter($this->dz->przebiegi(), fn($p) => ($p['data'] ?? '') === $data);
        $opis = $ost ? implode("\n", array_map(fn($p) => "- {$p['start']}: {$p['wynik']}" . ($p['bledy'] ? ' (' . implode('; ', $p['bledy']) . ')' : ''), $ost)) : '- brak jakiegokolwiek przebiegu dla tego dnia (sprawdz cron na serwerze)';
        $this->pow->wyslij('BLAD', "brak publikacji za $data", "Do godziny kontroli raport za $data nie zostal opublikowany.\n\nPrzebiegi:\n$opis\n\nOpublikowana pozostaje ostatnia prawidlowa para XML/MD5.");
        return 1;
    }

    public function raportTygodniowy(?string $doDnia = null): int
    {
        $koniec = new \DateTimeImmutable($doDnia ?? $this->dzis());
        $od = $koniec->modify('-7 days')->format('Y-m-d');
        $do = $koniec->modify('-1 day')->format('Y-m-d');
        $przebiegi = array_filter($this->dz->przebiegi(), fn($p) => ($p['data'] ?? '') >= $od && ($p['data'] ?? '') <= $do);
        $dni = [];
        for ($d = new \DateTimeImmutable($od); $d->format('Y-m-d') <= $do; $d = $d->modify('+1 day')) {
            $dni[$d->format('Y-m-d')] = $this->rejestr->dzien($d->format('Y-m-d')) !== null;
        }
        $ok = count(array_filter($dni));
        $bledy = [];
        $ostrz = [];
        foreach ($przebiegi as $p) {
            foreach ($p['bledy'] as $b) { $bledy[] = "{$p['data']}: $b"; }
            foreach ($p['ostrzezenia'] as $o) { $ostrz[] = "{$p['data']}: $o"; }
        }
        $pub = $this->archiwum->opublikowane();
        $poDniu = [];
        foreach ($pub as $m) {
            $poDniu[$m['data']] = $m['domy'];
        }
        ksort($poDniu);
        $zmiany = [];
        $statusy = [];
        $prev = null;
        foreach ($poDniu as $dzien => $dm) {
            if ($prev !== null && $dzien >= $od && $dzien <= $do) {
                foreach ($dm as $nr => $x) {
                    $p = $prev[$nr] ?? null;
                    if ($p && $p['cena'] !== $x['cena'] && $x['cena'] !== null) {
                        $zmiany[] = sprintf('%-4s poprzednia %s zl -> aktualna %s zl (od %s, roznica %+d zl)', $nr, number_format((int) $p['cena'], 0, ',', ' '), number_format((int) $x['cena'], 0, ',', ' '), $x['cena_od'], (int) $x['cena'] - (int) $p['cena']);
                    }
                    if ($p && $p['status'] !== $x['status']) {
                        $statusy[] = "$nr: {$p['status']} -> {$x['status']} ($dzien)";
                    }
                }
            }
            $prev = $dm;
        }
        $ost = Pomocnicze::czytajJson($this->stan . '/ostatnia-publikacja.json', []);
        $liczby = [];
        foreach (($ost['domy'] ?? []) as $x) {
            $liczby[$x['status']] = ($liczby[$x['status']] ?? 0) + 1;
        }
        $t = "Raport tygodniowy automatu raportowania cen GROEN 5 ($od - $do)\n\n";
        $t .= 'Poprawnosc dzialania: opublikowane dni ' . $ok . '/' . count($dni) . ($ok === count($dni) ? ' (OK)' : ' (BRAKI: ' . implode(', ', array_keys(array_filter($dni, fn($v) => !$v))) . ')') . "\n";
        $t .= 'Przebiegi: ' . count($przebiegi) . ', zablokowane/wycofane: ' . count(array_filter($przebiegi, fn($p) => $p['wynik'] !== 'opublikowano' && $p['wynik'] !== 'bez-zmian')) . "\n";
        $t .= 'Domy w ostatnim raporcie (' . ($ost['data'] ?? '-') . '): ' . array_sum($liczby) . ' (' . implode(', ', array_map(fn($k, $v) => "$k: $v", array_keys($liczby), $liczby)) . ")\n";
        $t .= 'Zasobow w XML: ' . ($ost['zasobow'] ?? 0) . "\n\n";
        $t .= "Zmiany cen:\n" . ($zmiany ? '- ' . implode("\n- ", $zmiany) : '- brak') . "\n\n";
        $t .= "Zmiany statusow:\n" . ($statusy ? '- ' . implode("\n- ", $statusy) : '- brak') . "\n\n";
        $t .= "Bledy:\n" . ($bledy ? '- ' . implode("\n- ", array_unique($bledy)) : '- brak') . "\n\n";
        $t .= "Ostrzezenia:\n" . ($ostrz ? '- ' . implode("\n- ", array_unique($ostrz)) : '- brak') . "\n";
        $kopia = Pomocnicze::czytajJson($this->stan . '/ostatnia-kopia.json');
        $t .= "\nOstatnia kopia zapasowa: " . ($kopia ? "{$kopia['nazwa']} ({$kopia['utworzono']})" : 'brak') . "\n";
        $this->pow->wyslij('RAPORT TYGODNIOWY', "$od - $do", $t);
        return 0;
    }

    public function backupTygodniowy(): int
    {
        return $this->zablokujPrzebieg(function (): int {
            try {
                $bl = $this->archiwum->weryfikujLancuch();
                if ($bl) {
                    $this->pow->wyslij('BLAD', 'archiwum: lancuch skrotow niezgodny', "Kontrola archiwum przed kopia wykryla:\n- " . implode("\n- ", array_slice($bl, 0, 20)));
                    return 1;
                }
                $info = (new Backup($this->kfg, Backup::cel($this->kfg), $this->dz))->wykonaj(Pomocnicze::teraz($this->kfg->strefa())->format('o-\WW'));
                Pomocnicze::zapiszAtomowo($this->stan . '/ostatnia-kopia.json', Pomocnicze::json($info));
                return 0;
            } catch (\Throwable $e) {
                $this->pow->wyslij('BLAD', 'kopia zapasowa nieudana', $e->getMessage());
                return 1;
            }
        });
    }

    public function odtworzZKopii(bool $wymus): int
    {
        $info = (new Backup($this->kfg, Backup::cel($this->kfg), $this->dz))->odtworz($wymus);
        $bl = (new Archiwum($this->kfg->dane . '/archiwum'))->weryfikujLancuch();
        if ($bl) {
            Komunikat::blad("Odtworzone archiwum: niezgodnosci lancucha:\n- " . implode("\n- ", $bl));
            return 1;
        }
        Komunikat::info("Odtworzono kopie {$info['nazwa']}; lancuch skrotow zgodny.");
        return $this->odtworzWww();
    }

    /** Odbudowa katalogu WWW z archiwum: ostatnia para XML/MD5 i wszystkie CSV z rejestru. */
    public function odtworzWww(): int
    {
        $pub = (new Archiwum($this->kfg->dane . '/archiwum'))->opublikowane();
        if (!$pub) {
            Komunikat::blad("Brak opublikowanych przebiegow w archiwum");
            return 1;
        }
        foreach ($pub as $m) {
            foreach (glob($m['_katalog'] . '/wynik/*.csv') ?: [] as $c) {
                $this->pub->publikujCsv(basename($c), (string) file_get_contents($c));
            }
        }
        $ost = end($pub);
        $nx = $this->kfg->k['publikacja']['plik_xml'];
        $xml = (string) file_get_contents($ost['_katalog'] . "/wynik/$nx");
        $this->pub->publikujPare($xml, md5($xml));
        $bl = $this->pub->kontrola($xml, []);
        Komunikat::info($bl ? "Kontrola po odtworzeniu: " . implode('; ', $bl) : "Katalog WWW odtworzony z przebiegu {$ost['data']} ({$ost['znacznik']}).");
        return $bl ? 1 : 0;
    }

    public function weryfikujArchiwum(): int
    {
        $bl = $this->archiwum->weryfikujLancuch();
        Komunikat::info($bl ? "Niezgodnosci:\n- " . implode("\n- ", $bl) : "Lancuch skrotow archiwum zgodny.");
        return $bl ? 1 : 0;
    }
}

<?php
declare(strict_types=1);

/*
 * Automat raportowania cen GROEN 5 do dane.gov.pl (spec. v1.3).
 * Uzycie (cron, PHP CLI 8.2+):
 *   php bin/run.php --publikuj                      glowny przebieg dnia (00:30)
 *   php bin/run.php --publikuj --tylko-jesli-brak   ponowienie (06:30, 12:30, 18:30)
 *   php bin/run.php --kontrola-dnia                 e-mail BLAD, gdy dzien nieopublikowany (13:00)
 *   php bin/run.php --raport-tygodniowy             poniedzialek 08:00
 *   php bin/run.php --backup-tygodniowy             niedziela 03:30
 *   php bin/run.php --odtworz-z-kopii [--wymus]     odtwarzanie po awarii (recznie)
 *   php bin/run.php --odtworz-www                   odbudowa katalogu WWW z archiwum (recznie)
 *   php bin/run.php --weryfikuj-archiwum            kontrola lancucha skrotow
 * Opcje: --config=PLIK (domyslnie config/konfiguracja.json), --data=RRRR-MM-DD (testy, symulacja),
 *        --zrodlo-pliki=KATALOG (zrodlo z plikow JSON zamiast API Webflow; testy).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
if (PHP_VERSION_ID < 80200) {
    fwrite(STDERR, "Wymagane PHP 8.2+, jest " . PHP_VERSION . "\n");
    exit(2);
}
foreach (['Pomocnicze', 'Konfiguracja', 'Zrodlo', 'Walidator', 'Pliki', 'Publikacja', 'Backup', 'Blokada', 'Automat'] as $m) {
    require_once dirname(__DIR__) . "/src/$m.php";
}

$opcje = getopt('', ['publikuj', 'tylko-jesli-brak', 'kontrola-dnia', 'raport-tygodniowy', 'backup-tygodniowy', 'odtworz-z-kopii', 'wymus', 'odtworz-www', 'weryfikuj-archiwum', 'config:', 'data:', 'zrodlo-pliki:']);
$plik = $opcje['config'] ?? dirname(__DIR__) . '/config/konfiguracja.json';
try {
    $kfg = new Groen\Konfiguracja($plik);
    $zrodlo = isset($opcje['zrodlo-pliki']) ? new Groen\ZrodloPliki($opcje['zrodlo-pliki']) : null;
    $a = new Groen\Automat($kfg, $zrodlo);
    $data = $opcje['data'] ?? null;
    if ($data !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $data)) {
        throw new InvalidArgumentException('--data w formacie RRRR-MM-DD');
    }
    $kod = match (true) {
        isset($opcje['publikuj']) => $a->publikuj($data, isset($opcje['tylko-jesli-brak'])),
        isset($opcje['kontrola-dnia']) => $a->kontrolaDnia($data),
        isset($opcje['raport-tygodniowy']) => $a->raportTygodniowy($data),
        isset($opcje['backup-tygodniowy']) => $a->backupTygodniowy(),
        isset($opcje['odtworz-z-kopii']) => $a->odtworzZKopii(isset($opcje['wymus'])),
        isset($opcje['odtworz-www']) => $a->odtworzWww(),
        isset($opcje['weryfikuj-archiwum']) => $a->weryfikujArchiwum(),
        default => (function (): int { fwrite(STDERR, "Brak polecenia. Zobacz naglowek bin/run.php\n"); return 2; })(),
    };
    exit($kod);
} catch (Throwable $e) {
    fwrite(STDERR, 'Blad: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n");
    exit(2);
}

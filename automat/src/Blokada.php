<?php
declare(strict_types=1);

namespace Groen;

/**
 * Blokada przebiegu przez atomowe mkdir() (dziala tez na sieciowych systemach plikow hostingu wspoldzielonego,
 * gdzie flock() bywa zawodny). Blokada starsza niz $przeterminowanie sekund jest uznawana za porzucona.
 */
final class Blokada
{
    private ?string $kat = null;

    public function __construct(private string $sciezka, private int $przeterminowanie = 900)
    {
    }

    public function zdobadz(): bool
    {
        $kat = $this->sciezka . '.d';
        if (@mkdir($kat, 0700)) {
            file_put_contents("$kat/info", json_encode(['czas' => time(), 'pid' => getmypid()]));
            $this->kat = $kat;
            return true;
        }
        $info = json_decode((string) @file_get_contents("$kat/info"), true);
        $czas = (int) ($info['czas'] ?? @filemtime($kat) ?: 0);
        if ($czas > 0 && time() - $czas > $this->przeterminowanie) {
            @unlink("$kat/info");
            @rmdir($kat);
            if (@mkdir($kat, 0700)) {
                file_put_contents("$kat/info", json_encode(['czas' => time(), 'pid' => getmypid(), 'przejeta' => $czas]));
                $this->kat = $kat;
                return true;
            }
        }
        return false;
    }

    public function zwolnij(): void
    {
        if ($this->kat !== null) {
            @unlink($this->kat . '/info');
            @rmdir($this->kat);
            $this->kat = null;
        }
    }
}

/** Komunikaty diagnostyczne: STDERR w wierszu polecen, w trybie WWW (CRON home.pl) prywatny dziennik. */
final class Komunikat
{
    public static ?string $plik = null;

    public static function blad(string $t): void
    {
        if (defined('STDERR')) {
            fwrite(STDERR, $t . "\n");
            return;
        }
        if (self::$plik !== null) {
            @file_put_contents(self::$plik, date('c') . ' ' . $t . "\n", FILE_APPEND | LOCK_EX);
        }
    }

    public static function info(string $t): void
    {
        if (PHP_SAPI === 'cli') {
            echo $t, "\n";
            return;
        }
        if (self::$plik !== null) {
            @file_put_contents(self::$plik, date('c') . ' ' . $t . "\n", FILE_APPEND | LOCK_EX);
        }
    }
}

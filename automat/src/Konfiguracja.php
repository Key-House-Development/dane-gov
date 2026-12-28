<?php
declare(strict_types=1);

namespace Groen;

/** Konfiguracja (config/konfiguracja.json) + sekrety (config/sekrety.php, poza repozytorium i archiwum). */
final class Konfiguracja
{
    public array $k;
    public array $sekrety;
    public string $katalogApp;
    public string $dane;
    public string $www;
    public string $katalogKonfiguracji;
    public string $plikKonfiguracji;

    public function __construct(string $plikKonfiguracji, ?string $plikSekretow = null)
    {
        $this->katalogApp = dirname(__DIR__);
        $this->plikKonfiguracji = $plikKonfiguracji;
        $k = Pomocnicze::czytajJson($plikKonfiguracji);
        if (!is_array($k)) {
            throw new \RuntimeException("Brak konfiguracji: $plikKonfiguracji");
        }
        $this->k = $k;
        $bazowy = dirname($plikKonfiguracji);
        $this->katalogKonfiguracji = $bazowy;
        $this->dane = self::sciezka($bazowy, $k['sciezki']['dane']);
        $this->www = self::sciezka($bazowy, $k['sciezki']['www']);
        if (isset($k['srodowisko']) && !in_array($k['srodowisko'], ['test', 'produkcja'], true)) {
            throw new \RuntimeException('Konfiguracja: srodowisko musi byc "test" albo "produkcja"');
        }
        // sciezki.sekrety (opcjonalnie): plik sekretow poza katalogiem aplikacji, np. poza public_html (wariant B home.pl)
        $plikSekretow ??= isset($k['sciezki']['sekrety']) ? self::sciezka($bazowy, $k['sciezki']['sekrety']) : $bazowy . '/sekrety.php';
        $this->sekrety = is_file($plikSekretow) ? (array) require $plikSekretow : [];
        date_default_timezone_set($k['strefa_czasowa']);
    }

    public static function sciezka(string $bazowy, string $s): string
    {
        if ($s === '') {
            return $bazowy;
        }
        $abs = preg_match('~^([A-Za-z]:[\\\\/]|/)~', $s) === 1;
        return rtrim($abs ? $s : $bazowy . '/' . $s, '/\\');
    }

    public function sekret(string $klucz): string
    {
        $v = $this->sekrety[$klucz] ?? '';
        return is_string($v) ? $v : '';
    }

    /** 'test' albo 'produkcja' (brak pola = produkcja, zgodnosc z wersja 1.0/1.1). */
    public function srodowisko(): string
    {
        return $this->k['srodowisko'] ?? 'produkcja';
    }

    public function strefa(): string
    {
        return $this->k['strefa_czasowa'];
    }
}

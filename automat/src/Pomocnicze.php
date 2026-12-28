<?php
declare(strict_types=1);

namespace Groen;

/** Wspolne narzedzia: zapis atomowy, JSON, skroty, katalogi. */
final class Pomocnicze
{
    public static function katalog(string $sciezka): string
    {
        if (!is_dir($sciezka) && !mkdir($sciezka, 0750, true) && !is_dir($sciezka)) {
            throw new \RuntimeException("Nie mozna utworzyc katalogu: $sciezka");
        }
        return $sciezka;
    }

    /** Zapis atomowy: plik tymczasowy w tym samym katalogu, potem rename(). */
    public static function zapiszAtomowo(string $plik, string $tresc): void
    {
        self::katalog(dirname($plik));
        $tmp = $plik . '.tmp-' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $tresc, LOCK_EX) !== strlen($tresc)) {
            @unlink($tmp);
            throw new \RuntimeException("Niepelny zapis: $plik");
        }
        if (!self::przenies($tmp, $plik)) {
            @unlink($tmp);
            throw new \RuntimeException("Nie mozna podmienic pliku: $plik");
        }
    }

    /**
     * Atomowa podmiana pliku. Na serwerze (Linux/FreeBSD) rename() jest atomowy i dziala takze dla plikow otwartych.
     * Na Windows (tylko testy lokalne) plik czytany przez inny proces moze chwilowo blokowac podmiane: ponawiamy,
     * NIGDY nie usuwajac wczesniej pliku docelowego (brak stanu bez pliku).
     */
    public static function przenies(string $z, string $do): bool
    {
        if (@rename($z, $do)) {
            return true;
        }
        if (PHP_OS_FAMILY === 'Windows') {
            if (is_file($do) && !is_writable($do)) {
                @chmod($do, 0644);
            }
            for ($i = 0; $i < 50; $i++) {
                usleep(100000);
                if (@rename($z, $do)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Zapis do archiwum: tylko nowy plik (nigdy nadpisanie). */
    public static function zapiszNowy(string $plik, string $tresc): void
    {
        if (file_exists($plik)) {
            throw new BladBlokujacy("Proba nadpisania pliku archiwum: $plik");
        }
        self::katalog(dirname($plik));
        $f = fopen($plik, 'xb');
        if ($f === false) {
            throw new BladBlokujacy("Proba nadpisania pliku archiwum: $plik");
        }
        fwrite($f, $tresc);
        fclose($f);
    }

    public static function czytajJson(string $plik, mixed $domyslnie = null): mixed
    {
        if (!is_file($plik)) {
            return $domyslnie;
        }
        $d = json_decode((string) file_get_contents($plik), true, 512, JSON_THROW_ON_ERROR);
        return $d;
    }

    public static function json(mixed $dane): string
    {
        return json_encode($dane, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    public static function sha256Pliku(string $plik): string
    {
        return hash_file('sha256', $plik);
    }

    public static function teraz(string $strefa): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone($strefa));
    }

    /** Opcje TLS cURL: zawsze weryfikacja certyfikatu; na Windows (testy lokalne) magazyn certyfikatow systemu. */
    public static function tls(\CurlHandle $ch): void
    {
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
            curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        }
    }

    /** Ustawia plik jako tylko do odczytu (444). */
    public static function zablokuj(string $plik): void
    {
        @chmod($plik, 0444);
    }
}

/** Blad danych lub publikacji: zatrzymuje publikacje dnia. */
class BladBlokujacy extends \RuntimeException
{
}

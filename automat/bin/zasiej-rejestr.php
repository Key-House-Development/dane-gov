<?php
declare(strict_types=1);
/* Jednorazowo przed pierwsza publikacja: wpisuje do rejestru zasob, ktory portal juz zna (extIdent i adres bez zmian),
   zeby nie zniknal ze zbioru. Uzycie: php zasiej-rejestr.php EXTIDENT DATA URL PLIK_CSV . Nie nadpisuje istniejacego rejestru. */
if (PHP_SAPI !== 'cli' || $argc !== 5) { fwrite(STDERR, "Uzycie: php zasiej-rejestr.php EXTIDENT DATA URL PLIK_CSV\n"); exit(2); }
foreach (['Pomocnicze', 'Konfiguracja', 'Zrodlo', 'Walidator', 'Pliki'] as $m) { require_once dirname(__DIR__) . "/src/$m.php"; }
[, $ext, $data, $url, $csv] = $argv;
$k = new Groen\Konfiguracja(dirname(__DIR__) . '/config/konfiguracja.json');
$plik = Groen\Pomocnicze::katalog($k->dane . '/stan') . '/rejestr.json';
if (is_file($plik)) { fwrite(STDERR, "Rejestr juz istnieje, nic nie zmieniono\n"); exit(1); }
$t = (string) file_get_contents($csv);
$nazwa = basename((string) parse_url($url, PHP_URL_PATH));
$kat = Groen\Pomocnicze::katalog($k->www . '/' . $k->k['publikacja']['katalog_csv']);
file_put_contents("$kat/$nazwa", $t);
(new Groen\Rejestr($plik))->zapisz([['data' => $data, 'extIdent' => $ext, 'url' => $url, 'plik' => $nazwa, 'md5_csv' => md5($t), 'sha256_csv' => hash('sha256', $t), 'domow' => null, 'opublikowano' => null, 'zasiane' => date('c')]]);
echo "Zapisano $ext ($data)\n";

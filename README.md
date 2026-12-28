# Ceny ofertowe Key House dla dane.gov.pl

Raporty powstają same, codziennie po północy (z ponowieniami o 2:17, 5:17, 11:17 i 17:17).

## Zmiana ceny

- **Lumina:** w Webflow zmień cenę lokalu, dopisz ją z datą na końcu historii cen i opublikuj stronę. Automat czyta ceny ze strony www.lumina.keyhouse.pl.
- **Lumina, lokal zarezerwowany:** strona nie pokazuje jego ceny, więc raport podaje ostatnią znaną. Gdy cena rezerwacji się zmieni, popraw ją w `stan/lumina/stan/ceny-strony.json`.
- **Wólka Załęska:** otwórz `cennik-wolka-zaleska.csv`, kliknij ołówek i dopisz nowy wiersz na końcu, np. `15A;Dostępny;124,32;899000;05.01.2027`. Starych wierszy nie kasuj. Sprzedaż: `15A;Sprzedany;124,32;;`. Na koniec Commit changes.

Raport danego dnia się nie zmienia. Cena zmieniona w ciągu dnia trafi do raportu następnego dnia.

## Czego nie zmieniać ręcznie

Plików `keyhouse*.xml`, `keyhouse*.md5` oraz folderów `csv`, `stan` i `automat`.

## Gdy raport nie powstanie

GitHub wysyła maila o nieudanym przebiegu. Powód jest w zakładce Actions, w kroku „Wynik”. Do czasu poprawki na portalu zostaje ostatni dobry raport.

# Sigurnost i privatnost

Sidrena cijena HR za WooCommerce obrađuje podatke lokalno unutar WordPress/WooCommerce instalacije.

## Ovlasti i promjene podataka

- Administratorske radnje zahtijevaju WooCommerce ovlast `manage_woocommerce`.
- AJAX i administratorske forme koriste WordPress nonce provjere.
- Spremanje vlastitih polja proizvoda dodatno provjerava WooCommerce nonce `woocommerce_save_data` i ovlast uređivanja proizvoda.
- Uvoz povijesnih cijena ne mijenja WooCommerce regularnu ni akcijsku cijenu.
- Uvoz radi pregled prije primjene i privremenu sigurnosnu kopiju podataka kojima upravlja plugin.

## Javni endpointi

CSV, XML, JSON cjenik, manifest arhive i opcionalna stranica Digitalni cjenik namjerno su javni resursi. Oni objavljuju samo katalog/cjenik prema odabranom opsegu. Ne objavljuju narudžbe, kupce, adrese kupaca, podatke o plaćanju ni administratorske podatke.

## Datoteke i uvoz

- CSV upload je ograničen na 10 MB.
- Uvoz odbija binarne datoteke, neuobičajeno široke retke i predugačka pojedinačna polja.
- Arhivski CSV/XML brišu se samo unutar vlastite mape plugina u WordPress uploads direktoriju.
- Generiranje snapshotova koristi lock kako bi se smanjio rizik paralelnog prepisivanja datoteka.
- Javni aktualni CSV/XML koriste kratkotrajni lokalni cache koji se invalidira pri promjeni proizvoda.

## Mrežni zahtjevi i telemetrija

Plugin ne šalje katalog, cijene, podatke kupaca ni telemetriju na Web Studio Šime ili treće strane. Nema pozadinskih vanjskih API poziva.

## Prijava sigurnosnog problema

Sigurnosne probleme prijavite putem: https://webstudiosime.hr/kontakt/

Nemojte javno objavljivati detalje ranjivosti prije nego što postoji mogućnost izdavanja popravka.

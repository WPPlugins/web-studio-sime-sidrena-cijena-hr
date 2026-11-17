# Sidrena cijena HR za WooCommerce — upute

## Što plugin radi

Plugin sprema zasebnu povijesnu sidrenu cijenu po WooCommerce stavci, prikazuje je uz aktualnu cijenu, validira osnovne podatke te generira odvojene javne CSV/XML cjenike proizvoda i usluga te arhivu snapshotova.

## Automatika od 1.0.3

Primarna pohrana zakazana je u 06:30, a provjere u 07:00, 07:30, 07:50, 10:30 i 10:50 prema vremenskoj zoni WordPressa. Provjere potvrđuju trenutačno stanje i valjanost datoteka; sam zakazani događaj nije dokaz izvršenja. Nakon pogreške slijedi najviše šest ponovnih pokušaja po danu i verziji kataloga. Gumbi CSV/XML u glavnom digitalnom cjeniku daju aktualne podatke; datoteke u arhivi predstavljaju stanje u trenutku pohrane.

Za pouzdano izvršenje bez posjeta postavite server cron koji često pokreće WordPress cron. Isključeni WP-Cron može biti opravdan kada ga zamjenjuje server cron. Ako hosting ne pokreće PHP, dodatak ne može izvršiti pohranu; provjerite zapis zadnjeg stvarnog izvršenja nakon oporavka. XML validacija zahtijeva proširenje XMLReader. Podaci i postojeći arhivski URL-ovi ostaju sačuvani pri nadogradnji.

## Važna logika sidrene cijene

Prema Odluci NN 101/2026, za opći režim dodatna/sidrena cijena je cijena bez posebnog oblika prodaje koja je vrijedila 10. rujna 2026. To nije mjesečna ili pomična referenca. Aktualna cijena može se mijenjati, a sidrena ostaje spremljena povijesna vrijednost dok se propis ne izmijeni ili ukine.

Za kategorije koje su već bile obuhvaćene prethodnom odlukom može ostati relevantan referentni datum 2. svibnja 2025. Plugin omogućuje zaseban datum po stavci upravo zbog takvih slučajeva.

## Preporučeni prvi koraci

1. Provjerite WordPress vremensku zonu (preporučeno `Europe/Zagreb`).
2. Provjerite zadani referentni datum u postavkama plugina.
3. Otvorite Pregled i provjerite sve objavljene WooCommerce stavke.
4. Masovno popunjavanje koristite samo ako znate da trenutna regularna cijena odgovara povijesnoj cijeni na referentni datum.
5. Provjerite proizvode/usluge na akciji i naziv posebnog oblika prodaje.
6. Otvorite javni CSV i XML te provjerite sadržaj.
7. Generirajte snapshot i provjerite arhivu.

## Novi proizvodi nakon referentnog datuma

Ne treba izmišljati cijenu koja nije postojala. Plugin može označiti stavku kao uvedenu nakon referentnog datuma. Datum WordPress objave je samo tehnički signal i konačnu odluku treba potvrditi administrator.

## Veliki webshopovi

Masovne radnje rade u paketima kako se ne bi opteretio hosting. Postojeće sidrene cijene se ne prepisuju. Za strogo vremenski točno generiranje snapshotova koristite pravi server cron i WP-CLI.

## WP-CLI

```bash
wp sidrena-cijena-hr snapshot
```

## Javni endpointi

- proizvodi: `/sidrena-cijena-hr/proizvodi.csv` i `/sidrena-cijena-hr/proizvodi.xml`
- usluge: `/sidrena-cijena-hr/usluge.csv` i `/sidrena-cijena-hr/usluge.xml`
- `/wp-json/sidrena-cijena-hr/v1/cjenik`
- `/wp-json/sidrena-cijena-hr/v1/manifest`

## Pravni izvori

- NN 101/2026, Odluka o isticanju dodatne cijene: https://narodne-novine.nn.hr/clanci/sluzbeni/2026_09_101_1212.html
- NN 101/2026, Odluka o objavi cjenika proizvoda i usluga: https://narodne-novine.nn.hr/clanci/sluzbeni/2026_09_101_1213.html

## Odricanje od odgovornosti

Plugin je tehnički alat. Ne predstavlja pravni savjet, pravno mišljenje ni jamstvo usklađenosti. Korisnik je odgovoran za točnost povijesnih cijena, primjenjivost pravila na svoje poslovanje i praćenje službenih tumačenja.


## Javna stranica Digitalni cjenik

Od verzije 0.5 plugin može objaviti čovjeku čitljivu virtualnu stranicu, zadano na:

`/digitalni-cjenik/`

Postavke su u **WooCommerce → Sidrena cijena HR → Cjenik i arhiva**. Možete uključiti ili isključiti:

- javnu stranicu,
- XML gumb,
- CSV gumb,
- arhivu snapshotova,
- broj dana arhive koji se prikazuje.

Stranica se ne sprema kao obična WordPress stranica u bazi; plugin je isporučuje preko vlastitog rewrite endpointa i koristi header/footer aktivne teme.

Za lakšu dostupnost kupcima preporučuje se dodati običnu internu poveznicu **Digitalni cjenik** na `/digitalni-cjenik/` u footer ili odgovarajući izbornik webshopa. Plugin namjerno ne mijenja footer ili izbornike automatski jer se struktura tema razlikuje.

Ako želite sadržaj prikazati unutar vlastite WordPress stranice, koristite shortcode:

`[sidrena_cijena_hr_cjenik]`

Ako webshop sadrži i proizvode i usluge, plugin objavljuje **dva odvojena cjenika**. Proizvodi koriste strukturu od 11 CSV stupaca, a usluge strukturu od 5 CSV stupaca. Ako postoji samo jedna vrsta stavki, prikazuje se samo pripadajući cjenik.

Javna stranica služi cjeniku konkretnog webshopa. Prezentacija samog plugina, prodajni sadržaj i marketinška dokumentacija nisu dio ove stranice.


## Početno postavljanje

Od verzije 0.6 plugin ima čarobnjak u 5 koraka pod **WooCommerce → Sidrena cijena HR → Početno postavljanje**.

1. Odabir profila: usluge, proizvodi ili oboje.
2. Odabir zadanog referentnog datuma i javne oznake cijene.
3. Izjava o tome odgovaraju li trenutačne regularne cijene povijesnom referentnom datumu.
4. Odabir mjesta prikaza te opsega javnog XML/CSV cjenika.
5. Pregled i potvrda.

Čarobnjak **ne kopira povijesne cijene automatski**. Ako korisnik potvrdi da su trenutačne regularne cijene jednake cijenama na referentni datum, masovno popunjavanje i dalje se pokreće zasebno iz Pregleda.


## Uvoz i izvoz povijesnih cijena (0.7)

Kartica **Uvoz / izvoz** namijenjena je webshopovima koji nakon referentnog datuma više nemaju iste aktualne cijene.

1. Preuzmite **predložak za unos** ili izvoz trenutačnih podataka.
2. U CSV-u uređujte samo povijesne/reference stupce: `sidrena_cijena`, `referentni_datum`, `uvedeno_nakon_referentnog_datuma`, po potrebi `naziv_posebnog_oblika_prodaje` i `tip_stavke`.
3. Ne mijenjajte `product_id` ako nije nužno; on je najpouzdanija veza s WooCommerce stavkom. SKU se koristi kao rezervno povezivanje.
4. Učitajte CSV i pregledajte preview. Redci s greškom neće se primijeniti.
5. Za novi shop odaberite **Popuni samo prazna polja**. Ako ispravljate već spremljene podatke provjerenim CSV-om, koristite **Zamijeni postojećim vrijednostima iz CSV-a**.
6. Prije primjene preuzmite sigurnosnu kopiju. Plugin dodatno čuva privremeni rollback meta podataka 7 dana.

Uvoz nikada ne mijenja aktualnu WooCommerce regularnu ili akcijsku cijenu.


## Veći webshopovi

Od verzije 0.9 plugin skenira objavljene proizvode u paginiranim batch-evima i CSV/XML generira streaming pristupom. Time se izbjegava učitavanje cijelog kataloga u jedan veliki PHP array. Masovne radnje koriste privremeni queue kandidata i obrađuju 40 stavki po zahtjevu.

Za read-only mjerenje stvarnog kataloga na serveru može se koristiti WP-CLI:

```bash
wp sidrena-cijena-hr benchmark
```

Naredba ne mijenja proizvode; prijavljuje broj obrađenih stavki, vrijeme i dodatni peak memory.


## Podrška
Primarni kanal tehničke podrške: **podrska@webstudiosime.hr**. Kod prijave problema navedite URL webshopa, verziju WordPressa/WooCommercea, verziju plugina, korake za reprodukciju i screenshot. PRO korisnici u predmet poruke mogu dodati **[PRO]**.

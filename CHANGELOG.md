# 1.0.7 — NN 132/2026

Public goods/service CSV/XML schema, legal business/location filenames, reference groups and independent exceptions, 11:00 reconciliation, replacement-based retention, preserved import/rollback and upgrade data. Merchant setup is required; see docs/nn132-setup.txt.

# Changelog

## 1.0.6

- Add a conditional first listing date field to simple products and variations.
- Preserve previously stored custom dates and all historical prices without a data migration.
- Validate real calendar dates and reject future dates without resetting existing metadata.
- Validate first listing dates in the public data and plugin CSV import using the existing anchor_date contract.


## 1.0.5

- Correct carry-in price intervals and calendar-day boundaries in Europe/Zagreb.
- Retain a bounded carry-in history entry and revalidate older frozen automatic references.
- Omit unverified numeric references, preserving verified manual data and independent anchor output.
- Convert the stored retail reference through WooCommerce tax display APIs.
- Preserve subscription periods and existing CSV/XML, archive, scheduler and PRO contracts.


## 1.0.4

- Retain bounded current CSV/XML preparation, native cache invalidation and private publication coordination.
- Preserve archive/index integrity, bounded retries and truthful execution evidence.
- Prioritize current public reads and morning publication alongside PRO background work.
- Support the existing product/service/variation model without an artificial 1,000-product limit.
- Preserve plugin identity, business prices, reference dates and archived files.

## 1.0.3
- Digitalni cjenik ima zasebnu Live karticu s postojećim CSV/XML, JSON API i Manifest URL-ovima, uz jasno označenu povijesnu arhivu.
- Jutarnja pohrana u 06:30 i provjere u 07:00, 07:30 i 07:50 prema vremenskoj zoni WordPressa; ograničeni ponovni pokušaji nakon pogreške ili zauzetog zaključavanja.
- Provjeren upis arhivskog indeksa, validacija CSV/XML para i objava dovršenih datoteka prije potvrde uspjeha. Prethodna valjana arhiva ostaje dostupna nakon neuspjele pohrane.
- Operativni zapis stvarnih izvršenja odvojen je od zakazanih događaja. Glavni gumbi digitalnog cjenika otvaraju aktualne feedove, arhiva povijesne datoteke.
- Uklonjen dvostruki sidreni blok pri uzastopnim WooCommerce filtrima cijene pretplate; period naplate ostaje uz aktualnu cijenu.
- Promjene u jutarnjem razdoblju odmah signaliziraju pohranu. Stvarno izvršenje ovisi o dostupnom WordPress/server cron pokretaču.

## 1.0.2
- WordPress.org review fix: uklonjen je generički URI zapis XML-a preko `XMLWriter::openURI()` / `fopen()`. XML se sada generira u memoriji, a lokalni cache i snapshot XML zapisuju se kroz WordPress Filesystem API.

## 1.0.1
- Sigurnosno i performansno pojačan javni REST/CSV/XML sloj: anonimni zahtjevi više ne izgrađuju puni katalog iznova pri svakom ponovljenom pozivu.
- Dodan kratkotrajni cache REST stranica i CSV/XML feedova uz trenutačnu invalidaciju nakon promjene proizvoda ili postavki.
- Brojanje proizvoda/usluga sada se radi jednim prolazom i cacheira, umjesto ponovljenog skeniranja po vrsti.
- Zadani javni opseg promijenjen je na „Sve osim potpuno skrivenih”; postojeća instalacija se pri nadogradnji s 1.0.0 jednom prebacuje na sigurniji zadani opseg, nakon čega administrator i dalje može ručno odabrati drugi opseg.
- Javni izvozi i shortcode više ne izlažu nacrte, privatne/neobjavljene ili lozinkom zaštićene proizvode.
- REST `per_page` ograničen je na 200 radi manjeg troška pojedinačnog anonimnog zahtjeva.

## 1.0.0
- Ispravljena dnevna pohrana: katalog koji sadrži proizvode sada dobiva najmanje jednu pohranu po lokalnom kalendarskom danu i kada nema promjene; katalog samo s uslugama i dalje sprema novu verziju samo nakon stvarne promjene.

- Prvo stabilno izdanje nakon završnog FREE/PRO regression testa.
- WordPress.org release cleanup: usklađen `readme.txt`, jedinstveni Plugin URI, uklonjen nepotreban `load_plugin_textdomain()` poziv i razvojni dokumenti koji nisu potrebni u distribuciji.
- Dashboard widget CSS premješten je u registrirani administratorski stylesheet.
- Dodatno pooštreno escapiranje statusnog HTML-a u pregledu CSV uvoza.
- Poslovna logika cijena, javnih cjenika i pohrana stanja nije mijenjana ovim release cleanupom.

## 1.0.0-rc.30

- Uvoz/izvoz više ne naziva radni izvoz postojećeg kataloga predloškom; gumb sada jasno glasi „Preuzmi radnu CSV tablicu”.
- Dodana dva originalna Web Studio Šime XLSX predloška javnog cjenika: proizvodi (11 stupaca) i usluge (5 stupaca), s uputama i službenom HOK poveznicom kao referencom.
- WordPress Dashboard widget dodatno je brendiran ikonom i prikazuje verziju FREE dodatka; postojeći statusi i brze radnje ostaju nepromijenjeni.
- Dopunjeni hrvatski i engleski tekstovi za nove predloške i radnu CSV tablicu.

## 1.0.0-rc.29

- Završni jezični audit: hrvatsko sučelje koristi hrvatske nazive za pohrane stanja, nadzor e-pošte, tehničke provjere i ostale administratorske pojmove.
- Dopunjena ugrađena engleska lokalizacija za novije FREE funkcije.
- Dodan WordPress widget "Sidrena cijena HR — pregled" na početnu Nadzornu ploču.

## 1.0.0-rc.28
- Barkod više nije obavezno validacijsko polje proizvoda. Prazan barkod ne stavlja proizvod u stanje „Za provjeru” ako proizvod barkod nema.
- Barkod i dalje ostaje dostupno polje te se izvozi u javni cjenik kada je upisan.
- Oznaka polja pojašnjena je u „Barkod (ako postoji)”.
- Bumpan je cache ključ tehničke provjere kako se stara upozorenja za barkod ne bi zadržala nakon nadogradnje.


## 1.0.0-rc.27
- Ispravljeno spremanje Sidrena cijena HR polja na WooCommerce varijacijama kroz standardni gumb „Spremi promjene”.
- Variation save sada prepoznaje WooCommerceov AJAX `save-variations` nonce umjesto da pogrešno zahtijeva `woocommerce_meta_nonce` koji u tom zahtjevu ne postoji.
- Provjera ovlasti za varijaciju veže se uz roditeljski proizvod; normalno spremanje jednostavnih proizvoda ostaje nepromijenjeno.
- Snapshot, CSV/XML, frontend i PRO logika nisu mijenjani.

## 1.0.0-rc.26
- Dodana kratka UX napomena uz ručno generiranje snapshota: automatska pohrana nakon promjene cijene radi u pozadini, ručni gumb služi za trenutačnu provjeru, a bez promjene podataka ne nastaje nova pohrana.
- Snapshot logika i deduplikacija nisu mijenjane.

## 1.0.0-rc.25
- Ispravljen prijelaz sa starog hash formata snapshota na kanonski fingerprint javnih podataka.
- Snapshoti iz rc.23/rc.24 bez oznake verzije fingerprinta uspoređuju se iz stvarnog arhiviranog CSV sadržaja, pa se ne stvara lažni duplikat.
- Novi snapshoti spremaju `fingerprint_version: 2`.

## 1.0.0-rc.24
- Ispravljena deduplikacija snapshota bez oslanjanja na `wp_tempnam()` i privremenu mapu hostinga.
- Fingerprint se računa iz kanonskih javnih podataka proizvoda/usluga, a stari split-v1 snapshotovi uspoređuju se čitanjem arhiviranog CSV-a.
- Identičan cjenik više ne stvara novu pohranu ni ručno, ni preko queued događaja, ni dnevnim cron pokretanjem.
- Ručno generiranje uklanja neizvršeni queued snapshot; usporedno generiranje prikazuje informativnu poruku umjesto pogrešne poruke o uploads pravima.

## 1.0.0-rc.23
- Spriječeno gomilanje sadržajno identičnih snapshotova u arhivi.
- Ručni i automatski snapshot ne stvaraju novi zapis ako se javni cjenik nije promijenio i već postoji odgovarajuća današnja pohrana.
- Za katalog s proizvodima zadržan je najviše jedan nepromijenjeni snapshot po lokalnom kalendarskom danu; service-only katalog dobiva novu pohranu samo nakon stvarne promjene.
- Dodan jasan admin status kada je snapshot preskočen jer nema promjena.
- Fingerprint usporedba kompatibilna je i s postojećim split-v1 snapshotovima bez brisanja stare arhive.

# 1.0.0-rc.22

- Digitalni cjenik sada koristi pravi full-bleed prikaz preko cijele širine viewporta, neovisno o max-width ograničenju WordPress teme ili parent containera.
- Ispravljen je prikaz arhive: ćelije Proizvodi i Usluge ponovno ostaju prave tablične ćelije, pa se CSV/XML datoteke usluga više ne vizualno prelijevaju u stupac proizvoda.
- Virtualna ruta `/digitalni-cjenik/` više ne nasljeđuje zadnju blog objavu iz glavnog WordPress queryja; uklonjen je i pogrešan admin-bar link `Uredi objavu`.
- Javni cjenik proširen je do 1460 px i dodatno zbijen na desktopu uz responzivan prikaz na manjim ekranima.

# 1.0.0-rc.21

- Javni Digitalni cjenik proširen je na maksimalno 1380 px i zbijen u kompaktniji desktop/mobile prikaz.
- Dodan je sažetak s ukupnim brojem stavki, brojem proizvoda/usluga i vremenom zadnje arhivirane pohrane.
- Kartice proizvoda/usluga, gumbi i real-time poveznice kompaktnije su organizirani; arhiva ima sticky zaglavlje i vlastiti scroll kako duga povijest ne bi rastezala stranicu.
- Javni CSV proizvoda i usluga sada koristi UTF-8 BOM i točka-zarez kao separator radi pravilnog otvaranja u hrvatskom Excelu, uz nepromijenjen redoslijed 11/5 stupaca.

# 1.0.0-rc.20

- Javni strojno čitljivi cjenici proizvoda i usluga potpuno su razdvojeni. Ako katalog sadrži obje vrste stavki, generiraju se dva zasebna cjenika, svaki u CSV i XML formatu.
- Cjenik proizvoda koristi 11 stupaca prema HOK predlošku; cjenik usluga koristi 5 stupaca i ne sadrži SKU, marku, jedinicu mjere, barkod ni dostupnost.
- Dodani su zasebni real-time endpointi `/sidrena-cijena-hr/proizvodi.csv|xml` i `/sidrena-cijena-hr/usluge.csv|xml`. Stari `/cjenik.csv|xml` URL više nikada ne vraća mješoviti cjenik.
- Snapshot jedne pohrane može sadržavati dva odvojena para datoteka (proizvodi i usluge); stari snapshoti ostaju čitljivi u arhivi tijekom retencije.
- Digitalni cjenik, arhiva, REST indeks i administratorski prikaz usklađeni su s novom podjelom.
- Dodano jednokratno osvježavanje rewrite pravila nakon nadogradnje radi novih javnih URL-ova.

# 1.0.0-rc.19

- Ispravljeno razdvajanje proizvoda i usluga u CSV/JSON izlazu. Usluge više ne izvoze product-only SKU, marku, barkod, jedinicu mjere, cijenu po jedinici ni dostupnost iz starih WooCommerce meta podataka.
- XML ponašanje ostaje nepromijenjeno i već je odvajalo podatke po vrsti stavke.

# 1.0.0-rc.18

- FREE Pregled ponovno detektira tehnički nepotpune WooCommerce stavke i prikazuje Spremno / Za provjeru bez izravnog prečaca za rješavanje.
- Prazna sidrena cijena uvijek ulazi u tehničku provjeru; kod stavke označene kao uvedene nakon referentnog datuma prikazuje se upozorenje za potvrdu oznake.
- Dodano pouzdano osvježavanje sažetka provjere nakon spremanja proizvoda i postavki.

# 1.0.0-rc.17

- Automatska provjera svih objavljenih stavki i pokazatelji spremnosti uklonjeni su iz FREE sučelja; ostaju u PRO auditu.
- Masovne radnje, osnovni cjenik, CSV/XML, snapshoti i arhiva ostaju dostupni u FREE dodatku.

# 1.0.0-rc.16
- Konačna cijena PRO licence usklađena je na 59 € godišnje za 1 webshop.
- PRO prezentacija pojašnjava da licenca vrijedi 12 mjeseci i ne obnavlja se automatski.

# 1.0.0-rc.15
- Referentni datum više nije proizvoljan: dopušteni su 10.09.2026. i 02.05.2025. za odgovarajuće ranije obuhvaćene kategorije proizvoda.
- Tehnička provjera upozorava na neodgovarajući referentni datum.

# 1.0.0-rc.14
- Tehnički audit: javni CSV/XML i REST cjenik više ne objavljuju nepotpuno konfiguriran profil.
- Live CSV/XML generira se iz aktualnog WooCommerce stanja pri svakom zahtjevu, bez vremenskog cachea koji bi mogao vratiti zastarjelu cijenu.
- Dodatna validacija jedinice mjere i cijene po jedinici.
- Upozorenje ako je WP-Cron isključen.

# 1.0.0-rc.13
- Uklonjena redundantna poruka "PRO dodatak je aktivan" s vrha svakog PRO odjeljka.
- Kada je licenca aktivna, status se prikazuje tamo gdje je koristan: u odjeljku Licenca; PRO radni prostor ostaje čist i kompaktniji.
- Link u popisu dodataka skraćen je na neutralni "PRO" umjesto ponavljanja statusa aktivacije.

# 1.0.0-rc.12
- Dodano praćenje najniže primijenjene cijene u 30 dana prije posebnog oblika prodaje.
- Dodan ručni fallback za provjerenu 30-dnevnu vrijednost kada plugin još nema punu povijest.
- Referenca iz automatske povijesti zamrzava se na početku sniženja kako bi ostala stabilna i kod dugotrajnijih akcija.
- Frontend proizvoda/varijacija prikazuje 30-dnevnu cijenu samo kada je proizvod na sniženju i podatak postoji.
- Administratorski CSV uvoz/izvoz podržava novu vrijednost, dok javni zakonski CSV/XML feed ostaje nepromijenjen.
- Dodane provjere, dokumentacija i HR/EN tekstovi za novu funkciju.

# 1.0.0-rc.11
- Free/PRO integracija sada razlikuje instaliran PRO dodatak od aktivne PRO licence.
- Kada je PRO instaliran bez važeće licence, PRO kartica vodi izravno na aktivaciju umjesto da pogrešno prikazuje PRO kao aktivan.
- Nakon valjane licence prikazuje se postojeći PRO radni prostor bez promjene Free funkcija.

# 1.0.0-rc.10
- Dokumentacija preuređena u početnički vodič "Pomoć / upute".
- Dodana kontekstualna brza pomoć na glavnim admin karticama.
- Dodan standard podrške, PRO prioritet i kopiranje tehničke dijagnostike.
- Proširene upute za unos cijena, prikaz kupcu, Digitalni cjenik, CSV/XML, snapshotove i rješavanje problema.

## 1.0.0-rc.9
- Označene glavne administrativne akcije "Otvori dokumentaciju" i "Ponovno provjeri" kao primarne akcije radi dosljednog prikaza uz aktivni PRO premium skin.

## 1.0.0-rc.8
- Ujednačene primarne radnje u Cjeniku i Kompatibilnosti.
- Dodana sigurna integracijska točka za PRO Excel izvoz na kartici Cjenik i arhiva.
- Učvršćen responsive layout kako širi sadržaji i akcije ne bi gurali administratorski ekran izvan širine.
- Zadržan notice sustav iznad brand bannera.

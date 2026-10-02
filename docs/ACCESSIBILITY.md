# Pristupačnost — Sidrena cijena HR

Cilj plugina je pratiti WordPress Accessibility Coding Standards i WCAG 2.2 AA za nova i izmijenjena sučelja.

## Što je provjereno u 0.11.1-beta.1

- semantički naslovi i navigacija u administratorskom sučelju
- `aria-current` za aktivne kartice i aktivni korak čarobnjaka
- nakon učitavanja administratorske stranice fokus se postavlja na aktivnu navigacijsku karticu plugina (na mobitelu na padajući izbornik), kako Tab ne bi ponovno kretao od WordPress admin bara
- tipkovnički fokus za poveznice, gumbe, radio kartice i prilagođene prekidače
- `aria-live` povratne informacije za kopiranje, uvoz i masovne radnje
- semantički `role=progressbar` s ažuriranim vrijednostima napretka
- tablice imaju `caption`, `scope=col` i smislen naziv stupca za radnje
- dekorativni statusni indikatori skriveni su od čitača ekrana, a status je dostupan tekstom
- javna stranica Digitalni cjenik ima vidljiv fokus, velike ciljeve za glavne gumbe i semantičku tablicu arhive
- podržani su `prefers-reduced-motion` i Windows/OS `forced-colors` način rada
- poveznice koje namjerno otvaraju novu karticu u adminu to najavljuju čitaču ekrana

## Ručni test prije 1.0

Prije stabilne verzije treba ručno potvrditi:

1. cijeli admin moguće je proći samo tipkovnicom (Tab / Shift+Tab / Space / Enter)
2. NVDA + Chrome/Firefox: navigacija, wizard, statusi, uvoz i progresne poruke
3. 200% i 400% zoom bez gubitka funkcionalnosti
4. Windows High Contrast / forced-colors
5. javna stranica Digitalni cjenik na desktopu i mobitelu
6. kontrast s aktivnim WordPress admin shemama boja

Automatska provjera ne zamjenjuje ručno testiranje sa stvarnim čitačem ekrana i tipkovnicom.

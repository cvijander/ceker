# Čeker

Mobilni „čeker" za magacin: učita PDF rezervacije iz Logika ili dnevnu listu porudžbina i vodi te kroz **donošenje** i **proveru** robe skeniranjem EAN barkoda — kao WMS skener, ali na starom Android telefonu.

**Pokreni:** https://cvijander.github.io/ceker/

## Šta radi
- Čita PDF rezervacije (šifra, EAN, naziv, količina, mesto u magacinu) i dnevnu listu porudžbina — direktno u browseru (pdf.js), ništa se ne šalje na server.
- **Donošenje:** lista poređana po mestima u magacinu; skeniran artikal se štiklira i pada na dno.
- **Provera:** stavku po stavku, redom; na kraju „To je to — možeš da pakuješ". Kod porudžbina javlja kad je svaka porudžbina kompletna.
- **Skener uređaja** (industrijski PDA, npr. Gembird POS-BSH5): ugrađeni skener kuca barkod direktno u Čeker, bez tastature na ekranu.
- Kamera uživo (html5-qrcode), ručni unos ili Bluetooth skener; upozorenje za artikal koji nije na listi i za višak.
- Pitanje za količinu kad treba više komada; napredak se čuva na telefonu (localStorage).

## Tehnologija
Jedan HTML fajl, vanilla JavaScript, pdf.js 3.11, html5-qrcode 2.3.8. Parser čita pozicije teksta u PDF-u i prepoznaje kolone po zaglavlju tabele (`src-parse.js`).

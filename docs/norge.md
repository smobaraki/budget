# Budget lokalt på Mac med Docker (Norge)

Dette oppsettet kjører Budget og MariaDB i Docker på din egen Mac. Appen er
bare tilgjengelig fra denne maskinen (127.0.0.1). Beløp vises i NOK,
grensesnittet er på norsk bokmål og tidssonen er Europe/Oslo.

## 1. Første oppstart

Fra mappen `~/Prosjekter/budget`:

```sh
APP_ID="bytt-til-app-id"
ENABLEBANKING_APP_ID="$APP_ID" \
ENABLEBANKING_KEY_FILE="$HOME/Prosjekter/$APP_ID.pem" \
docker/setup.sh
docker compose up -d --build
```

API-en har bekreftet at app-ID-en og nøkkelen passer sammen med en aktiv
produksjonsapplikasjon. Kontroller i kontrollpanelet at det er riktig app du
vil bruke. Hvis nøkkelen ligger et annet sted, bruk den faktiske filbanen.

`docker/setup.sh` lager `docker/.env` (chmod 600, aldri i git) med en ny
`APP_KEY` og et nytt databasepassord. Ta vare på `docker/.env` sammen med
sikkerhetskopiene dine: uten `APP_KEY` kan ikke tofaktornøklene leses.

Åpne <http://localhost:8080> og lag kontoen din (den første brukeren blir eier), eller
bruk `docker compose exec app php artisan budget:install`.

Velg «Norsk bokmål» under Profil hvis nettleseren din ikke allerede er på
norsk.

## 2. Enable Banking (DNB og Nordea)

1. Logg inn på <https://enablebanking.com/cp/applications>.
2. Sjekk at applikasjonen har ID-en som matcher nøkkelfilen du satte i
   `ENABLEBANKING_KEY_FILE`. Ikke fjern eksisterende redirect-URL-er.
3. Legg til nøyaktig denne redirect-URL-en i applikasjonen:
   `http://localhost:8080/bank/callback`
   Hvis Enable Banking krever HTTPS, start den lokale proxyen med
   `docker compose --profile https up -d` og bruk
   `https://localhost:8444/bank/callback`. Sett da også `APP_URL` til
   `https://localhost:8444` i `docker/.env`, og kjør `docker compose up -d`.
4. Er applikasjonen i «restricted»-modus, kobler du DNB- og Nordea-kontoene
   dine til applikasjonen i kontrollpanelet («Link accounts») med BankID.
   Bare kontoer som er koblet der, kan synkes.
5. I Budget: Bankforbindelser → Koble til bank → Norge → DNB eller Nordea →
   logg inn med BankID → velg hvilket budsjettkonto hver bankkonto hører til.

Kontoene synkes kl. 06, 11, 16 og 21 (norsk tid), og med «Synk nå». Samtykket
varer opptil 180 dager; appen varsler før det går ut, og da fornyer du det
med BankID.

Kontoer i annen valuta enn NOK kan ikke synkes inn i budsjettet.

## 3. American Express (CSV)

Amex har ikke PSD2-tilgang i Norge. Last ned kontoaktiviteten som CSV fra
americanexpress.com, lag en budsjettkonto som heter «Amex» (eller et annet
navn), og importer filen:

```sh
# Sett denne til husholdnings-sluggen fra URL-en, f.eks. kari
HUSHOLDNING=kari
# Forhåndsvisning, importerer ingenting
docker compose exec -T app php artisan budget:import-amex "$HUSHOLDNING" Amex - --dry-run < aktivitet.csv
# Importer
docker compose exec -T app php artisan budget:import-amex "$HUSHOLDNING" Amex - < aktivitet.csv
```

Bruk din egen husholdnings-slug i stedet for `kari`, som i
`http://localhost:8080/kari/budget`.

- Kjøp blir utgifter; refusjoner og innbetalinger blir inntekter. Koble en
  innbetaling fra Amex til den tilsvarende utbetalingen fra brukskontoen som
  en overføring.
- Rader som allerede er importert, hoppes over, så du kan importere samme
  eller en overlappende fil flere ganger.
- Er én rad feil, importeres ingenting, og feilene vises med radnummer.
- Transaksjonene havner i innboksen for godkjenning.

## 4. Daglig bruk

```sh
docker compose ps                 # status
docker compose logs -f app        # logger
docker compose down               # stopp (data beholdes)
docker compose up -d              # start igjen
git pull && docker compose up -d --build   # oppdater
```

Data ligger i Docker-volumene `budget_db-data` og `budget_storage`.
Sikkerhetskopi av databasen:

```sh
docker compose exec -T db sh -c 'mariadb-dump -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"' > budget-$(date +%F).sql
```

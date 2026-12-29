# Disabled-parking op de Ubuntu-VM

Deze container levert parkeerdata aan R2; core leest die bestanden afzonderlijk in. Docker Engine, de Compose-plugin en Git moeten op de Ubuntu-VM beschikbaar zijn. Voer de commando’s vanuit dezelfde `disabled-parking`-map uit. Gebruik `sudo docker` als jouw gebruiker geen Docker-toegang heeft.

## 1. Repo ophalen

```bash
git clone https://github.com/NIPKaart/disabled-parking.git
cd disabled-parking
```

## 2. Configuratie invullen

```bash
cp .env.example .env
chmod 600 .env
nano .env
```

Open in Cloudflare **R2 → nipkaart-imports** en kopieer het EU **S3 API endpoint**. Vul daarnaast de bestaande **Access Key ID** en **Secret Access Key** van het collectortoken in. Dit token heeft **Object Read & Write**, beperkt tot `nipkaart-imports`; gebruik hier geen core-credentials.

```dotenv
R2_ENDPOINT=https://ACCOUNT_ID.eu.r2.cloudflarestorage.com
R2_BUCKET=nipkaart-imports
AWS_ACCESS_KEY_ID=COLLECTOR_ACCESS_KEY_ID
AWS_SECRET_ACCESS_KEY=COLLECTOR_SECRET_ACCESS_KEY
COLLECTOR_INTERVAL_SECONDS=86400
```

Bewaar `.env` privé en commit het bestand niet. Bij een bestaande installatie pas je de bestaande `.env` aan in plaats van die opnieuw te kopiëren. Het collectortoken kan binnen deze bucket ook overschrijven en verwijderen; dat blijft een bekende beperking.

## 3. Starten

```bash
docker compose up -d --build
```

Controleer vooraf de registraties en vereiste broninstellingen (waaronder de Stockholm-sleutel) in de [collectorhandleiding](https://github.com/NIPKaart/disabled-parking#run). De scheduler start direct en wacht per dataset na succes standaard 24 uur. Na een fout wacht hij maximaal vijf minuten voor een nieuwe poging. Seriële verwerking kan extra tijd kosten. Na een mislukte catalogusupload blijft dezelfde levering bewaard. Compose regelt herstarts en persistente opslag, dus een extra cronjob is niet nodig.

## 4. Upload controleren

```bash
docker compose logs --tail 100 -f collector
```

`Delivered` bevestigt de upload. Met Ctrl-C verlaat je de logs; de container blijft draaien. Controleer daarna of dezelfde levering in core onder Imports verschijnt. Een beheerder beoordeelt de bron en publiceert de eerste catalogus handmatig. Daarna kan de [publicatiecontrole](data-import-contract.md#automatic-publication-of-established-datasets) een vervolgimport automatisch publiceren. Locatievoorstellen gaan naar moderatie.

## Aansluiting op core

Configureer in de **core-omgeving** dezelfde bucket en hetzelfde EU-endpoint, met aparte core-credentials beperkt tot `nipkaart-imports`. Voor automatische intake volstaat **Object Read** (LIST en GET). Alleen als core ook handmatige backenduploads archiveert, is schrijftoegang nodig. Houd de sleutels gescheiden.

```dotenv
DATASET_DELIVERIES_ENABLED=true
IMPORTS_R2_ENDPOINT=https://ACCOUNT_ID.eu.r2.cloudflarestorage.com
IMPORTS_R2_BUCKET=nipkaart-imports
IMPORTS_R2_ACCESS_KEY_ID=CORE_ACCESS_KEY_ID
IMPORTS_R2_SECRET_ACCESS_KEY=CORE_SECRET_ACCESS_KEY
```

Core ontdekt onbekende bronnen door het nieuwste bestand per map te valideren. Controleer vóór goedkeuring ook de actuele geografische referenties en de nog beschikbare objecten. Vernieuw na configuratiewijzigingen de configuratiecache en herstart de queue-worker. Met de Laravel-scheduler en queue-worker actief ontdekt core iedere vijf minuten nieuwe bestanden. Zie het [intakecontract](data-import-contract.md#core-bucket-intake-1216) voor de bestaande commando’s. Voor lokaal ontwikkelen tegen R2, zie [lokaal ontwikkelen](data-import-contract.md#local-development-against-r2).

## Kort beheer

Stoppen:

```bash
docker compose stop collector
```

Bijwerken vanuit de bestaande checkout op de gevolgde branch:

```bash
git pull --ff-only
docker compose up -d --build collector
docker compose logs --tail 100 collector
```

Voer de herstart alleen uit als het ophalen van de update is geslaagd. Compose behoudt het volume. Na uitsluitend gewijzigde credentials in `.env` gebruik je `docker compose up -d --force-recreate collector`.

Bewaar het Docker-volume. Gebruik geen `docker compose down -v`. Controleer in de EU-bucket alle vier de [bewaartermijnen](data-import-contract.md#permanent-collector-deployment-1217) per prefix met `wrangler r2 bucket lifecycle list nipkaart-imports --jurisdiction eu`.

Heb je eerder met `-p nipkaart-collector-staging` gewerkt, blijf die optie dan gebruiken bij alle Compose-commando’s, zodat je dezelfde container en hetzelfde volume beheert.

## Sleutels en herstel

Voer wijzigingen alleen uit na een beheerbesluit. Leg vooraf de werkende revisies, image-ID’s, Compose-projecten, volumes en laatste verwerkte leveringen vast. Bewaar geheimen uitsluitend in de beheerde configuratie.

- **Rotatie.** Controleer in Cloudflare de bucket, rechten en alle gebruikers van de oude sleutel. Maak per rol een vervanger met de benodigde rechten. Wissel één rol tegelijk. Vernieuw voor core de configuratiecache en de workers, of maak bij de collector de betrokken diensten opnieuw aan met hetzelfde volume (bij offstreet ook `observations`). Controleer met de nieuwe sleutel de eerstvolgende reguliere levering, LIST/GET en ontvangst in core. Trek daarna de oude sleutel in en controleer de volgende cyclus. Trek bij vermoed misbruik direct in, controleer gewijzigde en ontbrekende objecten tegen de ontvangsthistorie en herstel daarna de verbinding.
- **Upload.** Bewaar `pending.json` en `last.json`. Herstel verbinding of rechten en laat de scheduler dezelfde UUID en bytes opnieuw aanbieden. Controleer de SHA-256, de overgang naar `last.json` en de ontvangst in core. Onderzoek afwijkende bytes bij dezelfde sleutel zonder te overschrijven. Observaties halen bij de volgende poging verse gegevens op.
- **Uitval.** Meet vanaf herstel van core tot alle tijdens de uitval geleverde, goedgekeurde snapshots gevalideerd of verklaard zijn. Controleer scheduler, worker, wachtrij, volledige scan en ontvangst per UUID. Bij ingeschakelde meldingen kan de periodieke volledige scan een uur op zich laten wachten. Start zo nodig na toestemming meteen de volledige scan met `php artisan nipkaart:discover-deliveries --full --no-interaction`. Beoordeel te late imports apart. Controleer vóór bronactivatie welke wachtende ontvangstregistraties nog in R2 bestaan. Goedkeuring plant ook oude registraties in. Een ontbrekend object kan na retries een mislukte job en een afgewezen ontvangst opleveren.
- **Release.** Zet bij een incompatibele combinatie eerst de producent stil. Herstel de vorige compatibele image met hetzelfde project en volume. Controleer ook de leesbaarheid van bestaande pending-bestanden. Herstel core via de normale deployment van een compatibele revisie inclusief assets, configuratiecache en workers. Controleer schema en al opgeslagen formaten vooraf. Kies bij incompatibele gegevens een voorwaartse reparatie. Controleer na herstel de eerstvolgende levering tot en met kaart of moderatie.
- **Onjuiste publicatie.** Beperk eerst verdere automatische verwerking en zo nodig zichtbaarheid. Bewaar de import, bronclaims, identiteitsbesluiten en actuele database. Vergelijk `before_values` en nieuw aangemaakte records met latere publicaties, handmatige wijzigingen en verwijzingen in een geïsoleerde kopie. Beoordeel een gecorrigeerde nieuwere levering of een gerichte gegevensreparatie met behoud van UUID’s en historie. Controleer ontbrekende en nieuwe locaties apart, ook op de openbare kaart. Een code-rollback herstelt geen gepubliceerde gegevens.

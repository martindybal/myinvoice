# 5. Po instalaci a CLI nástroje

Ať jsi instaloval přes [Docker](03_Instalace_Docker.md) nebo
[nativně](04_Instalace_Nativni.md), poslední krok je stejný: otevři aplikaci
v prohlížeči a projdi úvodním průvodcem. Tato kapitola navíc shrnuje CLI
nástroje a plánované úlohy (cron) pro běžnou údržbu.

## 5.1 První spuštění

Otevři aplikaci v prohlížeči (u Dockeru **http://localhost:8080**, u nativní
instalace URL podle web serveru) — naskočí **setup wizard**. Provede tě
založením prvního dodavatele, administrátorského účtu a základní konfigurace.
Detailní popis: [První spuštění (setup wizard)](06_Setup_wizard.md).

## 5.2 Co nastavit hned po prvním přihlášení

- **Dodavatel** — IČO/DIČ, adresa, logo, číslování faktur, bankovní účty
  (Nastavení → Můj dodavatel; detail viz [Nastavení](36_Nastaveni.md)).
- **Odchozí pošta (SMTP)** — aby fungovalo odesílání faktur a upomínek.
- **Daňové nastavení** — typ poplatníka, perioda DPH, kód FÚ (pokud jsi plátce;
  viz [Výkazy DPH](29_Vykazy_DPH.md)).
- **Zabezpečení** — 2FA, IP allowlist, role uživatelů (viz [Bezpečnost](39_Bezpecnost.md)).
- **Plánované úlohy (cron)** — zálohy, párování plateb, upomínky
  (viz [§ 5.5 Cron skripty](#55-cron-skripty)).

## 5.3 Produkční doporučení

- Nasazuj za **HTTPS** (u Dockeru reverse proxy — viz
  [§ 3.8 HTTPS / TLS terminace](03_Instalace_Docker.md#38-https-tls-terminace)).
- Zapni **zálohy** a ověř, že běží (Systém → Plánované úlohy).
- Pinuj konkrétní verzi image a sleduj [Aktualizace](40_Aktualizace.md).

## 5.4 CLI nástroje

```bash
php api/bin/migrate.php              # spustí pending migrace
php api/bin/migrate.php --status     # vypíše stav migrací
php api/bin/setup.php                # interaktivní úvodní zřízení
php api/bin/sample.php               # vygeneruje testovací data (po setupu)
php api/bin/reset.php                # smaže všechna user-data (vyžaduje "ANO")
php api/bin/recompute-stats.php      # přepočítá agregované statistiky
```

## 5.5 Cron skripty

V `cmd/` jsou připravené `.cmd` (Windows Task Scheduler) i `.sh` (Linux cron) wrappery:

| Skript | Doporučená frekvence |
|---|---|
| `cron-cleanup` | 1× denně 03:00 |
| `cron-backup` | 1× denně 02:00 |
| `cron-backup-pdf` | 1× denně 02:30 |
| `cron-backup-documents` | 1× denně 02:35 |
| `cron-bank-scan` | každých 30 min |
| `cron-bank-email-notices` | každých 30 min |
| `cron-send-reminders` | 1× denně 09:00, Po–Pá |

Detaily v `cmd/README.md`.

**Obsah záloh:** `cron-backup` vytvoří ZIP s databází. `cron-backup-pdf`
vytvoří ZIP `*-pdf-*.zip` s PDF faktur a výkazů práce, přílohami vystavených
faktur, převzatými originály z `invoices-imported` a originály přijatých faktur
(PDF, ISDOC, ISDOCX, XML a JSON). Pro obnovu dokladů uchovávejte databázový
ZIP i tento soubor. Archivy používají pevné cesty `storage/...` také při
externím úložišti a nastaveném `MYINVOICE_DATA_DIR`.

`cron-backup-documents` zálohuje samostatnou sekci Dokumenty (`storage/documents`),
nikoli originály faktur. Pokud tato sekce neobsahuje soubory, ZIP nevznikne.

**Šifrování záloh:** volitelné heslo `cron.backup.password` v `cfg.php`
zašifruje všechny tři typy ZIP záloh (DB dump, PDF dokladů, sekce Dokumenty)
algoritmem AES-256. Pro rozbalení použijte 7-Zip, WinRAR nebo `unzip -P` —
vestavěný Průzkumník Windows šifrované AES-256 archivy neumí otevřít. Šifruje
se obsah souborů, názvy souborů uvnitř archivu zůstávají čitelné. Pokud je
heslo nastavené a PHP šifrování nepodporuje (libzip < 1.2), záloha se záměrně
nevytvoří a úloha skončí chybou — nešifrovaná záloha by vznikla jen omylem.

> 💡 **Relativní cesty v `cfg.php`.** Cestové klíče (`cron.backup.output_dir`,
> `storage.*`, `logging.path`, archivy přijatých/importovaných dokladů, DKIM)
> zadané relativně (např. `storage/backup`) se ukotvují k **rootu aplikace**,
> ne k pracovnímu adresáři procesu. Záloha tak skončí na očekávaném místě
> i když cron běží pod Task Schedulerem nebo systémovým cronem s jiným
> aktuálním adresářem. Absolutní cesty (vč. `C:\…` a UNC `\\server`) i
> `MYINVOICE_DATA_DIR` zůstávají beze změny.

**Kontrola, že úlohy běží:** otevři v aplikaci **Systém → Plánované úlohy**.
Každý cron skript si zapisuje vlastní heartbeat do tabulky `cron_runs`
(start, konec, exit code, JSON report). Stránka ukazuje pro každou
doporučenou úlohu kdy naposled úspěšně proběhla, a pokud poslední běh
chybí nebo je starší než `max_age_hours` (typicky 36 h), je tu varování
**Stáří** / **Selhává** / **Neběželo**. Tím se odhalí "cron vůbec není
nastavený" i "cron běží, ale failuje" — bez ohledu na OS (crontab vs.
Task Scheduler vs. Docker host).

### Kopie pravidelných záloh na OneDrive

Volitelné propojení posílá dokončené ZIPy přímo do složky aplikace na
OneDrivu přes Microsoft Graph. Běží ve třech stávajících úlohách, takže
nepotřebuje spuštěný počítač s klientem OneDrive. Bez nastaveného ID
aplikace zůstávají zálohy lokální.

**Pracovní složku záloh ponechte na soukromém místním disku.** Skript
`cron-backup.php` do ní před zašifrováním ZIPu dočasně zapisuje čitelný
SQL export. Pokud byste přímo synchronizovali tuto složku, klient by mohl
odeslat i samotný SQL soubor. Propojení přes Microsoft Graph odesílá
pouze dokončené archivy po kontrole šifrování všech položek.

1. Na důvěryhodném hostu připravte `app.secret_encryption_key`
   (32 náhodných bajtů v Base64) a samostatné silné heslo pro
   `cron.backup.password`. Heslo uschovejte také mimo server.
2. V Microsoft Entra zaregistrujte vlastní aplikaci pro účty ve všech
   organizacích a osobní účty Microsoft. V **Authentication** povolte
   **Allow public client flows**. Delegovaná oprávnění pro Microsoft Graph
   omezte na `Files.ReadWrite.AppFolder` a `offline_access`. Tajný klíč
   klienta není potřeba. Organizace musí povolit přihlášení kódem zařízení.
3. Nastavte `cron.backup.onedrive_client_id` na ID aplikace. V Dockeru použijte
   proměnné `MYINVOICE_SECRET_KEY`, `MYINVOICE_BACKUP_PASSWORD` a
   `MYINVOICE_ONEDRIVE_CLIENT_ID`. Po změně obnovte kontejner aplikace.
   Heslo, klíče a místní konfiguraci nikdy neukládejte do Gitu ani do logů.
4. V interaktivním terminálu pod účtem plánovaných úloh spusťte
   `php api/bin/onedrive.php connect`. V Dockeru použijte následující příkazy.
   Ověřte v prohlížeči název aplikace, účet a vyžádaná oprávnění. Přihlašovací
   kód nikomu neposílejte.

```bash
docker compose exec -u www-data app php api/bin/onedrive.php connect
docker compose exec -u www-data app php api/bin/cron-backup.php
```

Ověřte na OneDrivu ve složce **Apps → název aplikace** vznik ZIPu a zkuste
ho rozbalit. Pro kontrolu faktur a Dokumentů použijte též
`cron-backup-pdf.php` a `cron-backup-documents.php`. Prázdné zdroje
nevytvářejí archiv. ZIPy šifrují obsah pomocí AES-256, názvy položek jsou
viditelné. Vzdálená jména obsahují druh archivu, čas UTC a náhodnou příponu.
Místní úklid **nemaže kopie na OneDrivu**. Hlídejte volnou kapacitu.

Pokud se přenos nepodaří, lokální ZIP zůstane a v **Systém → Plánované úlohy**
se zobrazí chyba. Po nápravě spusťte příslušnou úlohu znovu. Při zrušení
souhlasu zopakujte propojení. Pro odpojení použijte `onedrive.php disconnect`
ještě před odstraněním ID z konfigurace a odeberte souhlas v účtu Microsoft.
Obnovovací token je zašifrovaný v `private/onedrive/session.enc` v datovém
adresáři. Kdo ovládne host, může získat přístup ke složce aplikace.

**Obnova celé instance** vyžaduje kromě ZIPů také konfiguraci, aplikační
klíče a zbývající data včetně vlastního nastavení instance. Uchovávejte
je odděleně podle kapitoly o zálohování Dockeru. Samotné propojení s
OneDrivem není nutné obnovovat, lze udělit nový souhlas.

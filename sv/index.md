---
title: Galette Stripe
description: Insticksmodul för betalning av medlemsavgifter och donationer med Stripe
---

Insticksmodulen ger

* ett betalningsformulär,
* en betalningshistorik,
* automatisk registrering av bidrag i Galette när betalningar har bekräftats.

![Betalningsformulär som visas för användare som *inte är
inloggade*](images/form_public.jpg)

> **Obs** — Din Galette-instans måste vara offentligt tillgänglig med ett
> giltigt SSL-certifikat.

## Installation

Hämta först insticksmodulen:

* [Hämta senaste
  Stripe-insticksmodulen!](https://github.com/galette-plugins/plugin-stripe/releases/latest)
* [Hämta nattbygget av
  Stripe-insticksmodulen!](https://galette.eu/download/plugins/galette-plugin-stripe-dev.tar.bz2)

Packa upp det hämtade arkivet i Galettes katalog `plugins`. Under Linux kan du
till exempel ersätta *{url}* och *{version}* med motsvarande värden:

```
$ cd /var/www/html/galette/plugins
$ wget {url}
$ tar xjvf galette-plugin-stripe-{version}.tar.bz2
```

## Initiera databasen

Insticksmodulen behöver flera tabeller i databasen för att fungera. Se [Galettes
gränssnitt för
insticksmoduler](https://doc.galette.eu/en/master/plugins/index.html#plugins-managment).

Klart, *Stripe*-insticksmodulen är installerad. :)

## Använda insticksmodulen

När insticksmodulen installerats läggs gruppen *Stripe* till i Galettes meny när
en användare är inloggad. Administratörer och personal kan då ange
inställningarna och visa betalningshistoriken.

![Insticksmodulens meny](images/galette_menu.jpg)

Betalningsformuläret finns bland Galettes offentliga sidor.

Bara *inloggade* användare kan betala bidrag *som förlänger medlemskapet*
(medlemsavgifter).

![Betalningsformulär som visas för inloggade användare](images/form.jpg)

Besökare som *inte är inloggade* kan bara betala bidrag *utan
medlemsförlängning* (donationer). Då skapas inget bidrag automatiskt i Galette.
Betalningen visas bara i insticksmodulens betalningshistorik med värdet ”Ingen”
i kolumnen ”Medlem”.

![Vyn med betalningshistorik](images/history.jpg)

## Inställningar

![Inställningsvyn](images/settings.jpg)

* **URL för Stripes webhook-slutpunkt**: URL som används för att skapa en
  ”Webhook” på föreningens Stripe-konto ([läs mer
  nedan](#create-a-webhook-and-get-the-corresponding-secret-key)).
* **Stripe-webhookhändelse**: namnet på händelsen som används för att skapa en
  ”Webhook” på föreningens Stripe-konto ([läs mer
  nedan](#create-a-webhook-and-get-the-corresponding-secret-key)).
* **Stripes publika nyckel**: uppgiften finns på föreningens Stripe-konto ([läs
  mer nedan](#get-the-api-keys)).
* **Stripes hemliga nyckel**: uppgiften finns på föreningens Stripe-konto ([läs
  mer nedan](#get-the-api-keys)).
* **Hemlig nyckel för Stripes webhook**: uppgiften finns i detaljerna för den
  ”Webhook” du behöver skapa på föreningens Stripe-konto ([läs mer
  nedan](#create-a-webhook-and-get-the-corresponding-secret-key)).
* **Land för ditt Stripe-konto**: välj land enligt inställningarna för
  Stripe-kontot ([läs mer
  nedan](#get-the-country-and-currency-defined-in-your-account-settings)).
* **Valuta för betalningar**: välj valuta enligt inställningarna för
  Stripe-kontot ([läs mer
  nedan](#get-the-country-and-currency-defined-in-your-account-settings)).
* **Bidragstyper**: i tabellen kan du inaktivera de [bidragstyper som
  konfigurerats i
  Galette](https://doc.galette.eu/en/master/usermanual/contributions.html#contributions-types)
  och som du inte vill erbjuda som betalningsorsak i formuläret.

  *Bidragstyper med beloppet noll eller utan angivet belopp erbjuds inte som
  betalningsorsak i formuläret, även om de inte är markerade som inaktiva i
  tabellen.*

  > **Obs** — En beskrivning som visas under varje betalningsorsak kan anges i
  > [Galettes konfiguration av
  > bidragstyper](https://doc.galette.eu/en/master/usermanual/contributions.html#contributions-types).

> **Obs** — Du kan bestämma vilka som får använda betalningsformuläret i
> Galettes inställningar. Välj önskat alternativ i [inställningarna för
> offentliga sidors
> synlighet](https://doc.galette.eu/en/master/usermanual/preferences.html#parameters).

### Om testläget

![Stripes testläge](images/stripe_menu_sandbox_mode.jpg)

Vi rekommenderar att du testar insticksmodulen i testläget. Se [Stripes
dokumentation](https://docs.stripe.com/sandboxes) för hur du konfigurerar en
sådan testmiljö.

> **Varning** — Använd aldrig riktiga kreditkortsnummer i detta läge, bara
> testkort. Se listan i [Stripes
> dokumentation](https://docs.stripe.com/testing#cards).

## Konfigurera ditt Stripe-konto

Se [Stripes dokumentation](https://docs.stripe.com/get-started/account) för hur
du skapar ett konto.

### Hämta landet och valutan i kontoinställningarna

Land och valuta efterfrågas vanligtvis när du skapar kontot. Uppgifterna finns i
kontoinställningarna:

![Menyn med Stripe-inställningar](images/stripe_menu_settings.jpg)

* *Settings > Business > Account details*

![Land i kontoinställningarna](images/stripe_settings_country.jpg)

* *Settings > Business > Bank accounts and currencies*

![Valuta i kontoinställningarna](images/stripe_settings_currency.jpg)

### Skapa en webhook och hämta dess hemliga nyckel

Den *Webhook* som behövs för att insticksmodulen ska fungera kan skapas via
menyn *Developers* längst ned till vänster på kontrollpanelen:

![Webhooks i utvecklarmenyn](images/stripe_developers_menu_webhooks.jpg)

*Endpoint URL* för din webhook visas i insticksmodulens inställningar, till
exempel `https://YOUR_DOMAIN_NAME/plugins/stripe/webhook`.

Bara en *Event* behöver anges för din webhook. Den visas också i inställningarna
och heter `payment_intent.succeeded`.

![Webhook skapad på Stripe-kontot](images/stripe_webhook_config.jpg)

När den skapats behöver du hämta dess *webhook secret key* till insticksmodulens
inställningar. Klicka på den du skapade i listan över webhooks:

![Lista över webhooks på Stripe-kontot](images/stripe_webhooks_list.jpg)

Den *hemliga webhook-nyckeln* kan kopieras från dess detaljer:

![Hemlig webhook-nyckel](images/stripe_webhook_secret.jpg)

### Hämta API-nycklarna

De *API-nycklar* som krävs finns i menyn *Developers* längst ned till vänster på
kontrollpanelen:

![API-nycklar i utvecklarmenyn](images/stripe_developers_menu_api_keys.jpg)

> **Obs** — Skapa en *Restricted key* för att minska följderna om nyckeln röjs.
> Den kan skapas utan att anpassa behörigheterna. Se [Stripes
> dokumentation](https://docs.stripe.com/keys#create-restricted-api-secret-key)
> för mer information.

![API-nycklar skapade på Stripe-kontot](images/stripe_api_keys.jpg)

### Aktivera nödvändiga betalningssätt

Stripe erbjuder många betalningssätt. Aktivera bara dem du vill använda i
kontoinställningarna.

* *Settings > Payments > Payment methods*

![Betalningssätt i
kontoinställningarna](images/stripe_settings_payment_methods.jpg)

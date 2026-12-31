# Ordo — Marketing Automation dla Magento Open Source

![Ordo — Marketing Automation dla Magento Open Source](.github/assets/hero.svg)

[![CI](https://github.com/michalper/ordo/actions/workflows/ci.yml/badge.svg)](https://github.com/michalper/ordo/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/michalper/ordo/graph/badge.svg?token=JYXG9P7692)](https://codecov.io/gh/michalper/ordo)
[![Quality Gate Status](https://sonarcloud.io/api/project_badges/measure?project=michalper_ordo&metric=alert_status)](https://sonarcloud.io/project/overview?id=michalper_ordo)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/michalper/ordo/badge)](https://scorecard.dev/viewer/?uri=github.com/michalper/ordo)
[![PHP](https://img.shields.io/badge/php-8.3%2B-777bb4)](composer.json)
[![Magento](https://img.shields.io/badge/magento-2.4.8%20%7C%202.4.9-orange)](composer.json)
[![Mage-OS](https://img.shields.io/badge/mage--os-4.2-orange)](#kompatybilność)
[![License: OSL-3.0](https://img.shields.io/badge/license-OSL--3.0-blue)](LICENSE)
[![Dependabot](https://img.shields.io/badge/dependabot-enabled-025E8C?logo=dependabot&logoColor=white)](.github/dependabot.yml)
[![Code Style](https://img.shields.io/badge/code%20style-Magento2%20Coding%20Standard-orange)](phpcs.xml.dist)
[![Open Issues](https://img.shields.io/github/issues/michalper/ordo)](https://github.com/michalper/ordo/issues)

*[Read in English](README.md)* · [ordo.marketing](https://ordo.marketing) ·
[Adobe Commerce Marketplace](https://commercemarketplace.adobe.com/michalper-ordo.html)

Marketing automation działający wewnątrz standardowego Magento Open Source — bez licencji Adobe Commerce B2B, bez
zewnętrznej subskrypcji MA. Triggery liczone są z danych, które Magento już ma (zamówienia, koszyki, klienci), albo z
niewielkiego własnego modelu danych dodanego obok nich.

Pokrywa zarówno klasyczną automatyzację lifecycle B2C, jak i triggery B2B, których zewnętrzne narzędzia MA
strukturalnie nie widzą.

## Funkcje

**B2B**

- Przypomnienia o ponownym zamówieniu na bazie historii zakupów klienta.
- Przypomnienia o wygasającej ofercie/wycenie (`ordo_offer`).
- Alerty limitu kredytowego (cron + `GET /V1/ordo/credit-limit/mine`), z opcjonalną twardą blokadą checkoutu przy
  100% wykorzystania, dla wszystkich albo tylko wybranych metod płatności.
- Workflow akceptacji zamówień — zamówienia powyżej limitu wydatków klienta są wstrzymywane do akceptacji/odrzucenia
  przez token w e-mailu, z eskalacją dla nierozpatrzonych.
- Gratis powyżej progu koszyka — pula produktów zdefiniowana w adminie, z kaskadowymi progami wartości koszyka,
  wybór przez REST.

**B2C**

- Odzyskiwanie porzuconych koszyków, limitowane na koszyk, plus trigger kampanii `checkout_abandoned` dla
  silniejszego, późniejszego sygnału lejka — klienta, który dotarł do kasy i przerwał, w odróżnieniu od tego,
  kto tylko dodał produkt do koszyka.
- E-mail powitalny przy rejestracji.
- E-mail win-back po N dniach nieaktywności, czyszczony automatycznie po kolejnym zamówieniu — albo wbudowany cron
  z jednym, ustalonym progiem, albo komponowalny trigger kampanii `customer_inactive` z własnym, konfigurowalnym
  oknem nieaktywności, do budowania kilku różnych kampanii win-back.
- SMS (Twilio) — akcja kampanii `send_sms`, ze śledzeniem statusu dostarczenia i obsługą opt-out.
- WhatsApp (Meta Cloud API) — akcja kampanii `send_whatsapp` wysyłająca zatwierdzone wcześniej szablony, z własnym
  cyklem zatwierdzania szablonów w adminie, webhookiem statusu dostarczenia i śledzeniem potwierdzeń odczytu.
- Powiadomienia Web Push — akcja kampanii `send_push` dostarczająca prawdziwe powiadomienia przeglądarki/systemu
  (RFC 8291/8292, bez SDK dostawcy), na każde urządzenie, z którego klient się zasubskrybował.
- RCS (Rich Communication Services) jako kanał wiadomości — akcja kampanii `send_rcs`, korzystająca z tych samych
  danych Twilio co SMS.
- Alerty o spadku ceny / powrocie do sprzedaży — klient lub gość obserwuje produkt z poziomu strony produktu,
  dwa cykliczne zadania cron wysyłają triggery kampanii `price_drop`/`back_in_stock` przy pierwszej realnej zmianie.
- Widgety "mało sztuk w magazynie" i "social proof" na stronie produktu, oraz popup zapisu do newslettera dla
  anonimowych odwiedzających (z podwójnym potwierdzeniem przez opcję Magento "Need to Confirm").
- Odzyskiwanie zawieszonych płatności — jedno przypomnienie dla zarejestrowanego klienta o zamówieniu zablokowanym
  w statusie `pending_payment` dłużej niż konfigurowalny czas (domyślnie 4 godziny, zanim Magento samo anuluje
  zamówienie).
- Wykrywanie ryzyka odejścia (churn) — sygnał własnego rytmu zamówień klienta (mediana interwału, nie sztywny próg
  nieaktywności), dostępny jako warunek segmentu/kampanii i uwzględniony w cotygodniowym digeście dla opiekuna.
- Trigger kampanii na urodziny / rocznicę rejestracji, odpalający się raz w roku kalendarzowym — data urodzenia,
  data rejestracji albo data pierwszego zamówienia klienta.
- Przypomnienie o porzuconej liście życzeń — wypełnia pustkę między porzuconym koszykiem a samym przeglądaniem,
  dla produktów dodanych do listy życzeń bez kolejnego zamówienia.
- Ankiety zero-party-data — pytanie NPS albo własne pytanie tekstowe/wyboru, odpowiedź wprost od klienta, do
  wykorzystania jako warunek segmentu/kampanii (`nps_score_at_least`/`nps_score_at_most`), w tym eskalacja
  odpowiedzi detraktora wprost do silnika przypisywania leadów przez akcję kampanii.
- Grywalizowany popup "zakręć kołem" — popup z limitem częstotliwości, losujący jedną z kilku skonfigurowanych
  nagród, opcjonalnie generujący prawdziwy, jednorazowy kupon.

**Lojalność i polecenia**

- Kupony z terminem ważności — kupon wygenerowany przez kampanię może być ważny przez określoną liczbę dni (pilnuje
  tego Ordo, bo Magento nie sprawdza ważności pojedynczego kuponu), a trigger "Kupon wkrótce wygaśnie" przypomina
  o nim klientowi przed końcem.
- Program lojalnościowy punktowy — klient zdobywa punkty za każde zamówienie i wymienia je na kupon, odrębny od
  istniejących progów lojalnościowych liczonych od liczby zamówień/wydatków. Strona "Moje punkty" w panelu klienta
  pokazuje saldo i historię, wymienia punkty jednym kliknięciem i pokazuje link polecający klienta.
- Cyfrowa karta lojalnościowa w portfelu — przycisk "Dodaj do Google Wallet" pokazujący aktualny stan punktów i
  próg lojalnościowy klienta jako skanowalną kartę.
- Grywalizowane kamienie milowe — automatyczne tagowanie klienta po osiągnięciu stałego progu liczby zamówień
  (1./5./10./25./50.) albo progu lojalnościowego, wykorzystujące istniejący trigger oparty na tagach.
- Dwustronne nagrody za polecenia — zarówno polecający (po pierwszym zamówieniu poleconego klienta), jak i
  polecony (po rejestracji) mogą być celem własnego triggera kampanii, z sygnałem duplikatu IP rejestracji
  oznaczającym podejrzenie samopolecenia na gridzie poleceń w adminie.

**Reklama i analityka**

- Synchronizacja grup odbiorców reklamowych z Google Ads, Meta i TikTok — eksport segmentu jako Custom Audience /
  grupy zaangażowania do remarketingu lub kampanii lookalike.
- GA4 / Meta Conversions API — dwie akcje kampanii raportujące konwersję bezpośrednio do Measurement Protocol
  Google Analytics 4 albo Meta Conversions API po stronie serwera, z pominięciem adblocków.
- Automatyczne alerty anomalii — dzienny cron wykrywa spadek przychodu kampanii albo odstający wskaźnik konwersji
  względem jej własnej, historycznej bazy.
- Cotygodniowe podsumowanie dla właściciela — poniedziałkowy e-mail z wysyłkami z tygodnia, zamówieniami i
  przychodem po wiadomościach, najlepszą i najsłabszą kampanią oraz otwartymi alertami (do włączenia).
- Wybór zwycięzcy testu A/B — decyzja na podstawie CTR (domyślnie), wskaźnika konwersji albo przychodu.

**Wspólny fundament**

- Tagowanie behawioralne — prymityw segmentacji, z którego korzysta każdy trigger powyżej.
- Podpis opiekuna handlowego w automatycznych e-mailach; tygodniowy digest grupujący nieaktywnych klientów per
  opiekun.
- Przypisywanie leadów — round-robin wg konfigurowalnej reguły (dopasowanie atrybutu klienta), odpalane przy
  rejestracji, przy przekroczeniu progu punktacji leada albo przez dowolny trigger kampanii za pomocą akcji
  `assign_lead_routing_rule`.
- Silnik kampanii — reguła "gdy X i Y, zrób Z", z warunkami/akcjami jako wtyczkami rejestrowanymi w `di.xml` i
  pełnym kontraktem REST. Wieloetapowy łańcuch `delay_minutes` może mieć warunek wyjścia sprawdzany przed każdym
  odłożonym krokiem, pomijający resztę po jego spełnieniu (np. klient już skonwertował), a kampania może
  wyłączyć z każdej akcji konfigurowalny procent dopasowanych klientów (grupa kontrolna) do prawdziwego pomiaru
  przyrostowego efektu względem grupy, która dostała wysyłkę.
- Kampanie dla zamówień gości — kampanie zamówień mogą działać też dla zamówień złożonych bez konta (opcja do
  włączenia). Zgoda pochodzi z listy newslettera Magento, a osobny warunek odróżnia gości od klientów.
- Blast do segmentu — jednorazowy/zaplanowany trigger "wyślij tę kampanię do segmentu": dociera raz
  do każdego klienta aktualnie pasującego do wybranego segmentu, opcjonalnie z opóźnieniem do
  wskazanej daty/godziny, wysyłany co najwyżej raz na zawsze dla każdego klienta niezależnie od
  liczby skanów potrzebnych do pokrycia dużego segmentu.
- Triggery kampanii "Klient wszedł do segmentu" / "Klient wypadł z segmentu" — kampania rusza dla każdego klienta,
  którego przynależność zmieniła się od poprzedniego przeliczenia segmentu.
- Formularz segmentu pisany zwykłymi zdaniami, z przyciskiem "Policz klientów", który działa też na
  niezapisanych warunkach (liczenie w tle), i z przejściem do listy pasujących klientów.
- Akcje zbiorcze dla całego segmentu — dodanie lub usunięcie tagu, punkty, przypisanie handlowca albo zmiana
  grupy klientów, wykonywane w tle. Te same akcje działają w kampaniach.
- Rabaty dla segmentu — warunek "Klient jest w segmencie Ordo" (jest / nie jest) we własnych regułach koszyka
  Magento, więc rabat może trafić do jednego segmentu bez generowania kuponów.
- Dwustronne konwersacje — administrator może odpowiedzieć wprost na przychodzącą wiadomość SMS/WhatsApp z
  gridu Konwersacji, nie tylko odebrać i otagować.
- Przewidywana najlepsza pora wysyłki — opcja do włączenia per akcja `send_email`, wysyła w
  historycznie najlepszej godzinie otwarcia/kliknięcia dla danego klienta (tylko e-mail — jedyny
  kanał z danymi o otwarciach/kliknięciach).
  Otwarcia i kliknięcia pochodzą z raportów SendGrid albo liczy je sam sklep.
- Zgoda na cookies przy śledzeniu — śledzenie na stronie może poczekać, aż odwiedzający zaakceptuje cookies, w
  komunikacie Magento albo w innym narzędziu do cookies.
- Śledzenie zachowań na stronie — bezzależnościowy snippet JS zamieniający odsłony stron/produktów/kategorii w
  tagi silnika kampanii, z opcjonalnym mostem wysyłającym śledzone zdarzenia do `dataLayer` istniejącego
  Google Tag Managera sklepu, triggerem exit-intent do popupów "ostatnia szansa" oraz triggerem/warunkiem
  wyszukiwania bez wyników na stronie.
- GraphQL API dla storefrontu — śledzenie, Moje oferty, Moje segmenty, status limitu kredytowego, obserwacja cen
  i subskrypcje Web Push, dla headlessowego/PWA Studio storefrontu bez żadnej strony renderowanej po stronie
  Magento. Cienkie wrappery nad tymi samymi klasami serwisowymi, które wywołują już istniejące endpointy REST —
  bez duplikacji logiki.
- Panel administracyjny — dashboard, kreator kampanii (edytowalny diagram [Drawflow](https://github.com/jerosoler/Drawflow)
  trigger(y) → warunki → akcje, wiele triggerów na kampanię, zagnieżdżone grupy warunków AND/OR), kalendarz kampanii (trigger/harmonogram akcji wszystkich
  kampanii w jednym miejscu), kreator ofert gratisów, diagnostyczny grid cykli reorder.
- Raporty i analityka — RFM/punktacja leadów, widok Customer 360 dla jednego klienta (RFM, prognozowane CLV,
  ryzyko odejścia, lojalność i przynależność do segmentów w jednym miejscu), analityka przychodów i kanałów
  (z atrybucją kuponu do kampanii) oraz wydajność produktów, porównanie kampanii, retencja kohortowa
  (opcjonalnie zwężona do jednej kampanii pozyskującej), oraz dzienny raport lejka zakupowego/odpadania klientów.
- Zgody i preferencje — śledzenie opt-out per kanał/temat po stronie admina (łącznie z eksportem/usunięciem RODO),
  a dodatkowo samoobsługowa strona "Preferencje komunikacji" dla zalogowanego klienta (REST + GraphQL, działa
  też headless) — w tym własny limit częstotliwości wiadomości, zawsze ściślejszy z dwóch: swojego i
  ogólnosklepowego — oraz wypisanie się jednym kliknięciem bez logowania (RFC 8058) przy każdej wysyłce
  `send_email`.
- Newsletter jako zgoda — zapis do newslettera Magento liczy się jako zgoda na promocyjne e-maile, a wypisanie się
  ją cofa.
- Kondycja nadawcy — sprawdza wpisy SPF i DMARC domeny, z której wychodzą e-maile, i pokazuje, ile e-maili wróciło
  w ostatnich 30 dniach.
- Stop dla nieistniejących adresów — gdy dostawca poczty (SendGrid) zgłosi, że adres nie istnieje, Ordo przestaje na
  niego pisać, dopóki klient go nie zmieni.
- Ostrzeżenie o stanie systemu — komunikat na górze panelu admina, gdy zadania cron Ordo przestają działać albo
  kolejka kampanii stoi, żeby zatrzymany cron nie przeszedł niezauważony.
- Tryb testowej wysyłki — dla kopii stagingowej lub testowej sklepu: każdy e-mail trafia na jeden adres testowy,
  a SMS, RCS, WhatsApp i push są tylko logowane, więc żaden prawdziwy klient nie dostaje wiadomości.

Każda funkcja ma własny przełącznik w **Stores → Configuration → Ordo Automation** i własne zadanie cron.

## Kompatybilność

- **Mage-OS** — moduł zainstalowany z Packagista i sprawdzony na Mage-OS 4.2.0 (na bazie Magento 2.4.9) z PHP 8.5:
  instalacja, strony panelu i kampania uruchomiona testowym zamówieniem.
- **Hyvä** — każdy element po stronie sklepu (skrypt do śledzenia zachowań, service worker Web Push, widgety
  popup/powiadomień/ankiet, strona "Moje oferty" w panelu klienta) to ręcznie pisany, bezzależnościowy JavaScript
  i zwykły HTML renderowany po stronie serwera — żadnego jQuery, Knockout, `x-magento-init` ani modułu RequireJS
  w `view/frontend/`, więc nic z tego nie opiera się na stosie JS Lumy. Nie jest potrzebny osobny moduł
  kompatybilności `hyva-themes/*`. Jeśli Twój motyw Hyvä ma skonfigurowane czyszczenie nieużywanych klas w
  `tailwind.config.js`, dodaj katalog `view/frontend` tego modułu do tablicy `content`, żeby kilka klas
  narzędziowych Tailwinda w `offer/index.phtml` przetrwało build.
- **Multi-store** — odczyty konfiguracji rozpoznają własny store klienta (nie "bieżący" store
  Magento), a kampanie/segmenty/reguły punktacji można przypisać do jednej lub kilku witryn przez
  własny multiselect w adminie (brak wyboru = bez ograniczeń, dopasowuje każdą witrynę). Patrz
  `docs/adr/0013`/`0014`.

## Instalacja

```bash
composer require michalper/ordo
bin/magento module:enable Ordo_Automation
bin/magento setup:upgrade
bin/magento cache:flush
```

Żeby wypróbować Ordo bez własnego sklepu, uruchom [sklep demo](demo/README.md): jedno polecenie Dockera stawia sklep
z przykładowymi danymi i trzema kampaniami.

## Dokumentacja

- [ROADMAP.md](ROADMAP.md) — co jest jeszcze otwarte.
- [docs/CHANGELOG.md](docs/CHANGELOG.md) — historia implementacji.
- [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) — mapa katalogów/klas.
- [VERIFICATION.md](VERIFICATION.md) — checklista instalacji/testów na żywej instancji Magento.
- [API.md](API.md) — referencja kontraktu usług REST, w tym odczyt segmentów, ich członków i logu wiadomości
  dla integracji ERP/BI/CRM.
- [CONTRIBUTING.md](CONTRIBUTING.md) — wymagania jakości/testów dla zmian.
- Lokalizacja: pliki CSV w `i18n/`, kluczowane względem `en_US.csv`. Dostępne: `en_US`, `pl_PL` (zweryfikowane przez
  native speakera), `de_DE`, `fr_FR`, `es_ES`, `it_IT`, `pt_BR`, `zh_Hans_CN`, `ja_JP`, `ru_RU`, `uk_UA`, `nl_NL`,
  `cs_CZ`, `ko_KR`, `tr_TR`, `ro_RO`, `hu_HU`, `sv_SE`, `sk_SK`, `sl_SI` (przetłumaczone maszynowo, czekają na
  przegląd native speakera).

## Licencja

Open Software License v. 3.0 (OSL-3.0) — zobacz [LICENSE](LICENSE). Dystrybucja przez Adobe
Commerce Marketplace wymaga OSL-3.0 i podziękowania dla Adobe, Inc. dla rozszerzeń bazujących na
kodzie Magento Open Source.

Copyright (c) 2026 Michał Per.

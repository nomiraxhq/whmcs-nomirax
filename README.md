<p align="left">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/nomirax-logo-white.png">
    <img src=".github/nomirax-logo-dark.png" alt="NomiraX" height="44">
  </picture>
</p>

# whmcs-nomirax

**NomiraX integration for WHMCS.** Your customers keep opening and answering support tickets in your WHMCS client area; your agents answer them from [NomiraX](https://nomirax.com).

> **Status: 0.2.0, in testing.** The module is complete but has not yet been run on a live WHMCS. There is no release yet; install it on a test WHMCS first.

## How it works

- When a customer opens a ticket or replies in WHMCS (client area or e-mail piping), the ticket appears in NomiraX within seconds.
- When an agent replies in NomiraX, the reply is added to the WHMCS ticket as a staff reply under **the agent's own WHMCS admin account**, and WHMCS sends its usual e-mail to the customer.
- The service or domain the customer picked for the ticket is sent along and shown in NomiraX next to the ticket number (e.g. "Web Hosting Basic · ornek.com · Active").
- Closing and reopening stay in step both ways; a department change in WHMCS moves the ticket to the mapped NomiraX queue; a ticket deleted in WHMCS is closed (not deleted) in NomiraX.

The module works **only with an API key issued in NomiraX** (Integrations / WHMCS). Every call in both directions is signed with that key (HMAC-SHA256 over `{timestamp}.{body}`). Your WHMCS admin credentials never leave your server: replies are written through WHMCS's own local API.

## Requirements

- WHMCS 8.x (PHP 7.4 or later) or 9.x (PHP 8.2 or later), with the cURL extension
- The WHMCS cron running (it retries, catches up and reports health)
- WHMCS reachable over **https** from NomiraX (replies are posted to the module)
- A NomiraX account (every plan, from Starter)

## Installation

1. **NomiraX:** open *Integrations / WHMCS*, connect your panel, and copy the **NomiraX address** and the **API key** (it starts with `nxp_` and is shown once).
2. **WHMCS:** upload the `modules/addons/nomirax` folder of this repository to `modules/addons/nomirax` in your WHMCS installation.
3. *System Settings / Addon Modules*: activate **NomiraX**, then *Configure*:
   - **NomiraX address** and **NomiraX API key** from step 1
   - optionally the department IDs to send (empty = all)
   - give your admin role access to the module.
4. Open *Addons / NomiraX* and press **Test connection**. NomiraX receives your staff list, departments and the module's address.
5. **NomiraX:** on the integration's *Staff* tab map each WHMCS admin to their NomiraX agent (same e-mail addresses are matched automatically), and map departments to queues. An agent without a mapped WHMCS admin cannot send public replies on these tickets (internal notes still work).

## What the module stores

Four tables, created on activation and kept on deactivation: `mod_nomirax_outbox` (events waiting to reach NomiraX), `mod_nomirax_sent` (messages NomiraX acknowledged), `mod_nomirax_deliveries` (replies NomiraX sent, so a retry is never written twice) and `mod_nomirax_state`.

## Security

- The API key is stored in the WHMCS addon settings (WHMCS encrypts password fields).
- Requests from NomiraX are accepted only with a valid signature and a timestamp within 5 minutes; check the server clock if the test fails.
- Report security issues privately to the NomiraX team, not in public issues.

---

## Türkçe

**WHMCS için NomiraX entegrasyonu.** Müşterileriniz destek taleplerini WHMCS müşteri panelinden açmaya ve yanıtlamaya devam eder; temsilcileriniz [NomiraX](https://nomirax.com) üzerinden yanıt verir.

> **Durum: 0.2.0, test aşamasında.** Modül tamamlandı ama henüz canlı bir WHMCS'te çalıştırılmadı. Önce bir test WHMCS'ine kurun.

### Kurulum

1. **NomiraX:** *Entegrasyonlar / WHMCS*'i açın, panelinizi bağlayın; **NomiraX adresini** ve **API anahtarını** (`nxp_` ile başlar, bir kez gösterilir) kopyalayın.
2. **WHMCS:** bu deponun `modules/addons/nomirax` klasörünü WHMCS kurulumunuzda `modules/addons/nomirax` altına yükleyin.
3. *Sistem Ayarları / Eklenti Modülleri*: **NomiraX**'i etkinleştirin, *Yapılandır*'da NomiraX adresini ve API anahtarını girin; yönetici rolünüze erişim verin.
4. *Eklentiler / NomiraX*'i açıp **Test connection**'a basın.
5. **NomiraX:** entegrasyonun *Personel* sekmesinde her WHMCS yöneticisini kendi temsilcisiyle, departmanları kuyruklarla eşleyin.

Modül yalnızca NomiraX'ten alınan API anahtarıyla çalışır; iki yöndeki her çağrı bu anahtarla imzalanır. WHMCS cron'u çalışıyor olmalı ve WHMCS'e NomiraX'ten https ile ulaşılabilmelidir.

## License

[MIT](LICENSE)

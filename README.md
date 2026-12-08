# whmcs-nomirax

**NomiraX integration for WHMCS.** Your customers keep opening and answering support tickets in your WHMCS client area; your agents answer them from [NomiraX](https://nomirax.com).

> **Status: in development.** There is no release yet. Watch this repository to hear when the first version is out.

## How it works

- A customer opens a ticket or replies in WHMCS → the ticket appears in NomiraX within seconds.
- An agent replies in NomiraX → the reply is added to the WHMCS ticket as a staff reply under the agent's own WHMCS staff account, and WHMCS sends its usual e-mail to the customer.
- Status, department and priority changes stay in step both ways.

The connector is an addon module that runs inside your WHMCS. Calls between WHMCS and NomiraX are signed (HMAC-SHA256) and retried when either side is unreachable. Your WHMCS admin credentials never leave your server.

## Requirements

- WHMCS 8.x and 9.x
- A NomiraX account (every plan, from Starter) with the WHMCS integration connected

## Installation

Installation steps will be published with the first release.

---

## Türkçe

**WHMCS için NomiraX entegrasyonu.** Müşterileriniz destek taleplerini WHMCS müşteri panelinden açmaya ve yanıtlamaya devam eder; temsilcileriniz [NomiraX](https://nomirax.com) üzerinden yanıt verir.

> **Durum: geliştiriliyor.** Henüz sürüm yok.

- Müşteri WHMCS'de talep açar ya da yanıtlar → talep saniyeler içinde NomiraX'te görünür.
- Temsilci NomiraX'te yanıtlar → yanıt, temsilcinin kendi WHMCS personel hesabıyla talebe eklenir ve WHMCS müşteriye her zamanki e-postasını gönderir.
- Durum, departman ve öncelik değişiklikleri iki yönde de eşitlenir.

Desteklenen sürümler: 8.x / 9.x. Tüm NomiraX paketlerinde (Starter'dan itibaren) kullanılabilir.

## License

[MIT](LICENSE)

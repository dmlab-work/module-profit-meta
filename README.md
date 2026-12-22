# DmLab_ProfitMeta

> The profit of every order, in Meta Ads.

[![CI](https://github.com/dmlab-work/module-profit-meta/actions/workflows/ci.yml/badge.svg)](https://github.com/dmlab-work/module-profit-meta/actions/workflows/ci.yml) [![codecov](https://codecov.io/gh/dmlab-work/module-profit-meta/graph/badge.svg)](https://codecov.io/gh/dmlab-work/module-profit-meta) [![Packagist Version](https://img.shields.io/packagist/v/dmlab/module-profit-meta)](https://packagist.org/packages/dmlab/module-profit-meta) [![Downloads](https://img.shields.io/packagist/dt/dmlab/module-profit-meta)](https://packagist.org/packages/dmlab/module-profit-meta) [![PHP](https://img.shields.io/packagist/dependency-v/dmlab/module-profit-meta/php)](https://packagist.org/packages/dmlab/module-profit-meta) [![License](https://img.shields.io/packagist/l/dmlab/module-profit-meta)](LICENSE) ![Magento](https://img.shields.io/badge/Magento-2.4-orange)

Meta channel of [DmLab_ProfitCore](https://github.com/dmlab-work/module-profit-core). It sends the profit of an order from the
server through the Conversions API, as an event of its own: `OrderProfit`. Your pixel and your `Purchase` events do not
change, and the browser learns nothing about the profit.

## Install
```bash
composer require dmlab/module-profit-meta
bin/magento module:enable DmLab_ProfitCore DmLab_ProfitMeta
bin/magento setup:upgrade
```

## Requirements
Magento 2.4.7+ · PHP 8.2–8.5 · Magento cron

## Set up
1. Events Manager → your dataset → Settings → Conversions API: **Generate access token**. An app is not needed.
2. Copy the ID of the dataset (pixel) your shop already uses.
3. **Magento**: Stores → Configuration → DMLab → Profit → Meta (per website). Enter both, save, then **Test Connection**.
   The test reads from the dataset and sends no event.

   ![Meta settings](.github/images/config.png)

4. Optional: enter a code from Events Manager → Test events, switch on **Test Mode** and the channel together, and place an
   order. Then switch **Test Mode** off.
5. Switch the channel on, if step 4 has not done it.

Meta has no dry run. **Test Mode** therefore sends real orders under another name, `OrderProfitTest`, which no ad set should
use. These orders are not sent as `OrderProfit` later.

## Bidding on profit
1. After the first orders `OrderProfit` appears in Events Manager. Review it there, because Meta asks for that before ads can
   use a new custom event.
2. In a Sales campaign create an ad set with the conversion location Website, the performance goal "Maximize value of
   conversions" and the conversion event `OrderProfit`. Meta recommends at least 100 events with 5 different values in the last
   14 days. A ROAS goal is then a goal on profit.
3. Add the columns of the custom event to your reports in Ads Manager. Those of `Purchase` stay as they are.

The event starts without a history, so an ad set has to learn again. Meta's own "Purchase profit" goal and "Profit" column
are not used: they need the profit in your `Purchase` event.

## Consent
An order needs `ad_storage`, `ad_user_data` and `ad_personalization`. How strict that is depends on the consent mode of the
core:

| Core mode | All three granted | One unknown | One denied |
|---|---|---|---|
| Only with consent | sent | not sent | not sent |
| Always, except after a refusal | sent | sent | not sent |
| Always | sent | sent | not sent |

A consent tool that never sets `ad_personalization` therefore means "not sent" in the default mode.

## What is sent
Order time, order number with the ID of the store view, profit, base currency, the address of the success page, the user agent
and at least one of these identifiers:

- the click: cookie `_fbc`, or the `fbclid` of the landing page, whichever is later
- the browser: cookie `_fbp`, written by the pixel
- SHA-256 of the customer's email or of the billing phone, off by default. Meta counts the email among the most important
  data for matching.

The IP address is off by default, too, and does not count as an identifier. An order without an identifier stays in the
reports of the core.

## Timing and limits
- An order is sent as soon as it becomes eligible, and up to 7 days after it was placed. Meta matches events best within an
  hour.
- Meta gets the profit known at that time. It has no way to change a value, so refunds and cancellations show only in the
  reports of the core.
- A loss is sent as 0, or not at all, depending on the settings of the core.
- "Sent" means that Meta took the event. Whether it was matched to a person or an ad shows only in the totals of Events Manager.
- Of a multi-address checkout at most one order is sent.

Everyone with access to the dataset can read the profit.

## Codes of Meta
The send log keeps the code of a refusal; failed requests are also in `var/log/system.log`, without personal data.

| Code | Meaning |
|---|---|
| `190`, `102` | the access token is not valid; generate a new one |
| `3`, `10`, `200` | the token may not write to this dataset |
| `100` | Meta refuses a value of the event or the dataset ID |
| `1`, `2` | temporary error; sent again automatically |
| `4`, `17`, `32`, `341`, `368`, `613`, `80004` | too many requests or blocked for a while; sent again automatically |
| `OTHER` | any other code; the number is in `var/log/system.log` |

After you corrected a setting, queue the failed orders again; `--order` takes the entity ID of the order:
```bash
bin/magento dmlab:profit:outbox:send --channel=meta --retry-failed         # failed after too many attempts
bin/magento dmlab:profit:outbox:send --channel=meta --order=42 --force     # rejected by Meta
```

## Tests
```bash
vendor/bin/phpunit -c Test/Unit/phpunit.xml    # PHPUnit 11.5 / 12.5
vendor/bin/phpunit -c Test/Unit/phpunit9.xml   # PHPUnit 9, Magento 2.4.7
```
Integration tests: see `Test/Integration/phpunit.xml`. No test contacts Meta.

## License

[OSL-3.0](LICENSE)

# Lineweb Restaurant Orders: QR Menu & Online Ordering for WordPress

![Lineweb Restaurant Orders on desktop and mobile](.github/assets/readme/lineweb-restaurant-orders-banner.png)

Lineweb Restaurant Orders is a free, self-hosted QR menu and online food ordering plugin for WordPress, created by [Andrew Matia / Lineweb](https://www.lineweb.gr/). Restaurants, cafés, and takeaway businesses can accept delivery, pickup, and dine-in orders directly from their own website.

Version 1.1.0 adds scheduled pickup and a temporary pause for new orders. There is no Pro edition, feature gate, trial, commission, author telemetry, or upgrade prompt.

## Product preview

![Lineweb Restaurant Orders order-management dashboard](.github/assets/readme/admin-orders.jpg)

<table>
  <tr>
    <td width="33.33%">
      <img src=".github/assets/readme/home-mobile.jpg" alt="Restaurant menu homepage on mobile" />
    </td>
    <td width="33.33%">
      <img src=".github/assets/readme/product-mobile.jpg" alt="Restaurant product options on mobile" />
    </td>
    <td width="33.33%">
      <img src=".github/assets/readme/checkout-mobile.jpg" alt="Restaurant checkout on mobile" />
    </td>
  </tr>
  <tr>
    <td align="center"><sub>Mobile menu, banners, categories, and recommendations</sub></td>
    <td align="center"><sub>Variants, extras, dietary details, and notes</sub></td>
    <td align="center"><sub>Delivery, pickup, dine-in, tips, and payment</sub></td>
  </tr>
</table>

<table>
  <tr>
    <td width="50%">
      <img src=".github/assets/readme/admin-settings.jpg" alt="Lineweb Restaurant Orders settings" />
    </td>
    <td width="50%">
      <img src=".github/assets/readme/admin-qr.jpg" alt="Restaurant ordering QR-code generator" />
    </td>
  </tr>
  <tr>
    <td align="center"><sub>Store, privacy, payment, and notification settings</sub></td>
    <td align="center"><sub>Local QR-code generation and print preview</sub></td>
  </tr>
</table>

<sub>Screenshots use fictional local demo data. Food photography is shown under the [Unsplash License](https://unsplash.com/license) and is not bundled with the plugin.</sub>

## Included

- Food products, categories, variants, extras, dietary labels, and allergens.
- Delivery, pickup, and optional table ordering.
- Optional scheduled pickup with preparation time, store-local time slots and a pause-new-orders control.
- Server-authoritative totals with cash and optional Stripe payments.
- Order management, tracking, receipts, QR codes, aggregate reporting, and optional PWA support.
- Optional Twilio WhatsApp notifications and configurable privacy retention.

See [`readme.txt`](readme.txt) for installation, service disclosures, privacy behavior, and the full feature list.

## Scheduled pickup

<table>
  <tr>
    <td width="50%"><img src=".github/assets/readme/pickup-checkout-mobile.png" width="320" alt="Customer selecting a pickup time at checkout" /></td>
    <td width="50%"><img src=".github/assets/readme/pickup-tracking-mobile.png" width="320" alt="Confirmed pickup time in private order tracking" /></td>
  </tr>
  <tr>
    <td align="center"><sub>Choose a store-local pickup time</sub></td>
    <td align="center"><sub>Keep the accepted time with the order</sub></td>
  </tr>
</table>

![Preparation time, pickup intervals and pause-new-orders settings](.github/assets/readme/pickup-settings-desktop.png)

In **Settings > Opening Hours**, enable scheduled pickup, set preparation minutes and choose an interval. Customers can select **As soon as possible** or a time in the next 24 hours. Availability refreshes in checkout and is checked again on the server. Accepted times appear in token-protected customer tracking, merchant order views and printable receipts.

The schedule uses the WordPress timezone and handles overnight hours and daylight-saving changes. Accepted orders retain their stored local time and offset if the timezone changes later. This feature does not reserve capacity per time slot, schedule delivery, or accept new orders while the store is closed.

**Pause new orders** keeps the menu visible and rejects new submissions. Existing orders and payment confirmations remain intact. Resume manually by turning the setting off.

## Requirements

- WordPress 6.2 or newer.
- PHP 7.4 or newer.
- Node.js 24 and Composer 2 only when developing or rebuilding assets.

## Development

```bash
composer install
npm ci
npm run build
composer test
composer lint
npm run test:js:syntax
bash tools/test-runtime.sh
```

The isolated WordPress integration environment uses `npm run wp-env -- start`, followed by `npm run test:php`.

Build the WordPress-ready archive with:

```bash
npm run build:release
```

Development and test files remain in GitHub for review. The release builder excludes them from the installable plugin ZIP.

## Security

Please do not publish exploitable security details in a public issue. Follow [`SECURITY.md`](SECURITY.md) for responsible reporting.

## Support and custom work

Use the WordPress.org support forum for the included plugin features. For tailored integrations or restaurant-specific workflows outside the included scope, visit [www.lineweb.gr](https://www.lineweb.gr/).

## Copyright and license

Copyright 2025-2026 Andrew Matia / Lineweb. Lineweb Restaurant Orders is licensed under GPL-2.0-or-later; see [`LICENSE`](LICENSE). Third-party components retain their original copyrights and compatible licenses; see [`LICENSE.md`](LICENSE.md).

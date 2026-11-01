<p align="center"><img src="https://res.cloudinary.com/dtfbvvkyp/image/upload/v1566331377/laravel-logolockup-cmyk-red.svg" width="400"></p>

<p align="center">
<a href="https://travis-ci.org/laravel/framework"><img src="https://travis-ci.org/laravel/framework.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://poser.pugx.org/laravel/framework/d/total.svg" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://poser.pugx.org/laravel/framework/v/stable.svg" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://poser.pugx.org/laravel/framework/license.svg" alt="License"></a>
</p>

## Deployment: Queues & Scheduler (required in production)

Blocking work — order/registration emails and FCM push notifications — runs on
**queues**. For it to actually defer off the request thread, production needs a
non-`sync` queue driver **and** a running worker:

1. **Queue driver.** In `.env`:
   ```
   QUEUE_CONNECTION=database
   ```
   - New installs already default to this (`.env.example`).
   - Existing installs are switched from `sync` to `database` automatically during
     the software update (only `sync`/empty is changed; any other configured driver is left as-is).
   - After editing `.env`, run `php artisan config:clear` (and `config:cache` if you cache config).
   - The `jobs` / `failed_jobs` tables are created by `php artisan migrate`.

2. **Scheduler cron (one entry, drives the worker + cache warming).** On cPanel/shared
   hosting add a single cron running every minute:
   ```
   * * * * * /usr/local/bin/ea-php82 /home/USERNAME/public_html/artisan schedule:run >> /dev/null 2>&1
   ```
   Use your PHP 8.3+ CLI path and project path. Each minute the scheduler starts a
   `queue:work --stop-when-empty` worker for `high`, `default,low`, `exports` and the
   auction queues, but only while that queue holds a job. With supervisor, run the
   long-lived workers in `installation/supervisor-workers.conf` instead and set
   `QUEUE_SCHEDULED_WORKER=false` (see `.claude/docs/operations.md`).

**Local development** can keep `QUEUE_CONNECTION=sync` (jobs run inline, no worker
needed). If you set `database` locally, run `php artisan queue:work --queue=high,default,low`
in a terminal or queued mail/push will wait in the `jobs` table.

## Airtel Money Uganda

The app supports Airtel Money Uganda as a UGX digital-payment gateway. Setup,
merchant credential, sandbox, and live-mode instructions are in
[`docs/payments/airtel-money-uganda.md`](docs/payments/airtel-money-uganda.md).

Check it: `SELECT count(*), queue FROM jobs GROUP BY queue;` (growing = worker not
keeping up) and `php artisan queue:failed`. Queued work: notification listeners
(email + FCM push) on named queues (`high`/`default`/`low`).

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains over 1500 video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the Laravel [Patreon page](https://patreon.com/taylorotwell).

- **[Vehikl](https://vehikl.com/)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Cubet Techno Labs](https://cubettech.com)**
- **[Cyber-Duck](https://cyber-duck.co.uk)**
- **[British Software Development](https://www.britishsoftware.co)**
- **[Webdock, Fast VPS Hosting](https://www.webdock.io/en)**
- **[DevSquad](https://devsquad.com)**
- [UserInsights](https://userinsights.com)
- [Fragrantica](https://www.fragrantica.com)
- [SOFTonSOFA](https://softonsofa.com/)
- [User10](https://user10.com)
- [Soumettre.fr](https://soumettre.fr/)
- [CodeBrisk](https://codebrisk.com)
- [1Forge](https://1forge.com)
- [TECPRESSO](https://tecpresso.co.jp/)
- [Runtime Converter](http://runtimeconverter.com/)
- [WebL'Agence](https://weblagence.com/)
- [Invoice Ninja](https://www.invoiceninja.com)
- [iMi digital](https://www.imi-digital.de/)
- [Earthlink](https://www.earthlink.ro/)
- [Steadfast Collective](https://steadfastcollective.com/)
- [We Are The Robots Inc.](https://watr.mx/)
- [Understand.io](https://www.understand.io/)
- [Abdel Elrafa](https://abdelelrafa.com)
- [Hyper Host](https://hyper.host)
- [Appoly](https://www.appoly.co.uk)
- [OP.GG](https://op.gg)

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

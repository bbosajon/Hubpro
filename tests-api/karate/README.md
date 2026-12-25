# Karate v6 API suite

Gherkin API tests for the customer, vendor and delivery man apps. They run against a local host only
(`karate-config.js` refuses anything but `localhost`, `127.0.0.1` or `*.test`).

```bash
npm run test:api:fetch   # once: downloads the standalone Karate jar (Java 17+) to tests-api/karate/lib/
npm run test:api         # refreshes the QA accounts, then runs every feature
```

- `KARATE_BASE_URL` changes the host (default `https://backend-6valley-ecommerce-cms.test`).
- Logins read `playwright/.auth/qa-accounts.json`, written by `php artisan e2e:qa-accounts`.
- The HTML report is `tests-api/karate/target/karate-reports/karate-summary.html`.
- Writes clean up after themselves (the cart scenario removes the item it adds).

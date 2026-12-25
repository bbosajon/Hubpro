function fn() {
  var baseUrl = java.lang.System.getenv('KARATE_BASE_URL') || 'https://backend-6valley-ecommerce-cms.test';
  var host = new java.net.URI(baseUrl).getHost();

  if (!(host === 'localhost' || host === '127.0.0.1' || host.endsWith('.test'))) {
    karate.fail('KARATE_BASE_URL must be localhost, 127.0.0.1 or a .test host, never a live server: ' + baseUrl);
  }

  var qaAccountsFile = java.lang.System.getenv('E2E_QA_ACCOUNTS') || 'playwright/.auth/qa-accounts.json';

  karate.configure('ssl', true);
  karate.configure('headers', { Accept: 'application/json', lang: 'en' });

  return {
    baseUrl: baseUrl,
    apiUrl: baseUrl + '/api/v6/',
    qaAccounts: karate.read('file:' + qaAccountsFile),
    maxResponseMs: 1000,
    envelope: { identical_code: '#string', message: '#string', content: '#present', errors: '#array' }
  };
}

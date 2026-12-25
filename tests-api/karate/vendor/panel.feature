@vendor
Feature: Vendor app endpoints

  Background:
    * def login = callonce read('../auth/vendor-login.feature')
    * configure headers = { Accept: 'application/json', lang: 'en', Authorization: '#("Bearer " + login.token)' }

  Scenario Outline: GET <endpoint> returns the vendor's data
    Given url apiUrl + '<endpoint>'
    When method get
    Then status 200
    And match response == envelope
    And match response.identical_code == 'data_fetched_200'
    And assert responseTime < maxResponseMs

    Examples:
      | endpoint                          |
      | seller/profile                    |
      | seller/shop                       |
      | seller/orders                     |
      | seller/products                   |
      | seller/products/all               |
      | seller/products/top-selling       |
      | seller/products/most-popular      |
      | seller/products/stock-out         |
      | seller/dashboard/order-statistics |
      | seller/dashboard/monthly-earnings |
      | seller/categories                 |
      | seller/brands                     |
      | seller/coupons                    |
      | seller/refunds                    |
      | seller/reviews                    |
      | seller/withdraws                  |
      | seller/withdraws/methods          |
      | seller/notifications              |
      | seller/delivery-men               |
      | seller/reports/overview           |
      | seller/shipping/methods           |
      | seller/retail/transactions        |

  Scenario: The profile belongs to the signed-in QA vendor
    Given url apiUrl + 'seller/profile'
    When method get
    Then status 200
    And match response.content.data.email == qaAccounts.vendor.email

  Scenario: The order list is paginated
    Given url apiUrl + 'seller/orders'
    When method get
    Then status 200
    And match response.content contains { data: '#array', pagination: '#object' }

@customer
Feature: Signed-in customer endpoints

  Background:
    * def login = callonce read('../auth/customer-login.feature')
    * configure headers = { Accept: 'application/json', lang: 'en', Authorization: '#("Bearer " + login.token)' }

  Scenario Outline: GET <endpoint> returns the customer's data
    Given url apiUrl + '<endpoint>'
    When method get
    Then status 200
    And match response == envelope
    And match response.identical_code == 'data_fetched_200'
    And assert responseTime < maxResponseMs

    Examples:
      | endpoint                                    |
      | customer/profile                            |
      | customer/orders                             |
      | customer/wishlist                           |
      | customer/cart                               |
      | customer/addresses                          |
      | customer/wallet/transactions                |
      | customer/loyalty/transactions               |
      | customer/support-tickets                    |
      | customer/compare                            |
      | customer/coupons/applicable                 |
      | customer/restock-requests                   |
      | customer/products/shop-again?limit=10&offset=1 |

  Scenario: The profile belongs to the signed-in QA customer
    Given url apiUrl + 'customer/profile'
    When method get
    Then status 200
    And match response.content.data.email == qaAccounts.customer.email

  Scenario: A product added to the cart can be removed again
    Given url apiUrl + 'products/search'
    And params { name: 'Galaxy', limit: 1, offset: 1 }
    When method get
    Then status 200
    * def productId = response.content.data[0].id

    Given url apiUrl + 'customer/cart/items'
    And form field id = productId
    And form field quantity = 1
    When method post
    Then status 200
    And match response.identical_code == 'cart_item_added_200'
    * def cartItemId = response.content.data.in_cart_key

    Given url apiUrl + 'customer/cart'
    When method get
    Then status 200
    And match response.content.data[*].id contains cartItemId

    Given url apiUrl + 'customer/cart/items/' + cartItemId
    When method delete
    Then status 200
    And match response.identical_code == 'cart_item_removed_200'

    Given url apiUrl + 'customer/cart'
    When method get
    Then status 200
    And match response.content.data[*].id !contains cartItemId

  Scenario: Adding zero of a product is refused with a field error
    Given url apiUrl + 'customer/cart/items'
    And form field id = 1
    And form field quantity = 0
    When method post
    Then status 422
    And match response.identical_code == 'unprocessable_entity_422'
    And match response.errors[*].error_code contains 'quantity'

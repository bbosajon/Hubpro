@shared
Feature: Every app's private endpoints refuse a missing, bad or foreign token

  Scenario Outline: GET <endpoint> without a token is refused with <code>
    Given url apiUrl + '<endpoint>'
    When method get
    Then status 401
    And match response == envelope
    And match response.identical_code == '<code>'

    Examples:
      | endpoint             | code              |
      | customer/profile     | unauthorized_401  |
      | seller/profile       | token_expired_401 |
      | delivery-man/profile | token_expired_401 |

  Scenario Outline: GET <endpoint> with a made-up token is refused
    Given url apiUrl + '<endpoint>'
    And header Authorization = 'Bearer madeuptokenmadeuptokenmadeuptoken1234'
    When method get
    Then status 401
    And match response.identical_code == '<code>'

    Examples:
      | endpoint             | code              |
      | customer/profile     | unauthorized_401  |
      | seller/profile       | token_expired_401 |
      | delivery-man/profile | token_expired_401 |

  Scenario: A customer token does not open the vendor or delivery man apps
    * def customer = call read('../auth/customer-login.feature')
    Given url apiUrl + 'seller/profile'
    And header Authorization = 'Bearer ' + customer.token
    When method get
    Then status 401
    Given url apiUrl + 'delivery-man/profile'
    And header Authorization = 'Bearer ' + customer.token
    When method get
    Then status 401

  Scenario: A vendor token does not open the customer or delivery man apps
    * def vendor = call read('../auth/vendor-login.feature')
    Given url apiUrl + 'customer/profile'
    And header Authorization = 'Bearer ' + vendor.token
    When method get
    Then status 401
    Given url apiUrl + 'delivery-man/profile'
    And header Authorization = 'Bearer ' + vendor.token
    When method get
    Then status 401

  Scenario Outline: Login with a missing password is refused with a field error on <endpoint>
    Given url apiUrl + '<endpoint>'
    And form field <field> = 'someone@example.test'
    When method post
    Then status 422
    And match response.identical_code == 'unprocessable_entity_422'
    And match response.errors[*].error_code contains 'password'

    Examples:
      | endpoint                | field          |
      | auth/login              | email_or_phone |
      | seller/auth/login       | email          |
      | delivery-man/auth/login | phone          |

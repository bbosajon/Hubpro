@ignore
Feature: Delivery man login used by the delivery man features

  Scenario: Log the QA delivery man in
    Given url apiUrl + 'delivery-man/auth/login'
    And form field country_code = qaAccounts.delivery_man.country_code
    And form field phone = qaAccounts.delivery_man.phone
    And form field password = qaAccounts.delivery_man.password
    When method post
    Then status 200
    And match response.identical_code == 'login_success_200'
    And match response.content == { token: '#string', token_type: 'Bearer' }
    * def token = response.content.token

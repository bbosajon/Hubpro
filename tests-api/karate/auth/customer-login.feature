@ignore
Feature: Customer login used by the customer features

  Scenario: Log the QA customer in
    Given url apiUrl + 'auth/login'
    And form field email_or_phone = qaAccounts.customer.email
    And form field password = qaAccounts.customer.password
    And form field type = 'email'
    When method post
    Then status 200
    And match response.identical_code == 'login_success_200'
    And match response.content == { token: '#string', token_type: 'Bearer' }
    * def token = response.content.token

@deliveryman
Feature: Delivery man app endpoints

  Background:
    * def login = callonce read('../auth/deliveryman-login.feature')
    * configure headers = { Accept: 'application/json', lang: 'en', Authorization: '#("Bearer " + login.token)' }

  Scenario Outline: GET <endpoint> returns the delivery man's data
    Given url apiUrl + '<endpoint>'
    When method get
    Then status 200
    And match response == envelope
    And match response.identical_code == 'data_fetched_200'
    And assert responseTime < maxResponseMs

    Examples:
      | endpoint                              |
      | delivery-man/profile                  |
      | delivery-man/orders                   |
      | delivery-man/orders/current           |
      | delivery-man/orders/search?search=1   |
      | delivery-man/earnings                 |
      | delivery-man/wallet                   |
      | delivery-man/withdraws                |
      | delivery-man/reviews                  |
      | delivery-man/notifications            |
      | delivery-man/cash-collections         |
      | delivery-man/emergency-contacts       |
      | delivery-man/chats                    |
      | wholesale/delivery-man/orders         |
      | wholesale/delivery-man/orders/summary |

  Scenario: The profile belongs to the signed-in QA delivery man
    Given url apiUrl + 'delivery-man/profile'
    When method get
    Then status 200
    And match response.content.data.phone == qaAccounts.delivery_man.phone

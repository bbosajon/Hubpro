@customer @public
Feature: Customer catalogue endpoints a guest can read

  Scenario Outline: GET <endpoint> returns the v6 envelope within the time budget
    Given url apiUrl + '<endpoint>'
    When method get
    Then status 200
    And match response == envelope
    And match response.identical_code == 'data_fetched_200'
    And assert responseTime < maxResponseMs

    Examples:
      | endpoint                                    |
      | config                                      |
      | languages                                   |
      | categories                                  |
      | brands                                      |
      | banners                                     |
      | shops                                       |
      | coupons                                     |
      | flash-deals                                 |
      | featured-deals                              |
      | deal-of-the-day                             |
      | attributes                                  |
      | products/latest?limit=10&offset=1           |
      | products/featured?limit=10&offset=1         |
      | products/best-selling?limit=10&offset=1     |
      | products/top-rated?limit=10&offset=1        |
      | products/search?name=Galaxy&limit=10&offset=1 |
      | products/suggestions?name=Gal               |

  Scenario: Searching for a known product name returns it
    Given url apiUrl + 'products/search'
    And params { name: 'Galaxy', limit: 10, offset: 1 }
    When method get
    Then status 200
    And match response.content.data == '#[_ > 0]'
    And match each response.content.data contains { id: '#number', name: '#string', slug: '#string' }

  Scenario: A guest gets a guest identity
    Given url apiUrl + 'get-guest-id'
    When method get
    Then status 200
    And match response.content == { guest_id: '#number', guest_token: '#string' }

@local @local_catquizlab
Feature: The database's readiness on the settings page (#182 AK06, DoD03)
  As a person who runs experiments
  I want to see what the database says about the workers I configure, and read it again on request
  So that a warning or an unread value is in front of me — and infrastructure details only for those who may run

  Scenario: With the right to run experiments the findings are shown, kept, and read again with the session key
    Given I log in as "admin"
    And I visit "/local/catquizlab/index.php?tab=settings"
    # Folded, and not read before somebody opens it (#199 AK04): without JavaScript by its link.
    Then "[data-region='catquizlab-dbreadiness-fold']" "css_element" should exist
    And "[data-region='catquizlab-dbreadiness']" "css_element" should not exist
    When I visit "/local/catquizlab/index.php?tab=settings&show=dbready"
    Then "[data-region='catquizlab-dbreadiness']" "css_element" should exist
    And I should see "Database readiness" in the "[data-region='catquizlab-dbreadiness']" "css_element"
    And "[data-region='catquizlab-dbreadiness'] tr[data-key='connections']" "css_element" should exist
    And "[data-region='catquizlab-dbreadiness'] table[aria-label='Database readiness']" "css_element" should exist
    # Each finding with its status in words, never a colour alone.
    And "[data-region='catquizlab-dbreadiness'] tr[data-status] .badge" "css_element" should exist
    When I click on "Read again" "button" in the "#region-main" "css_element"
    Then "[data-region='catquizlab-dbreadiness']" "css_element" should exist
    And "[data-action='catquizlab-dbrefresh']" "css_element" should exist
    # Without the session key the parameter reads nothing again and breaks nothing: the kept findings.
    And I visit "/local/catquizlab/index.php?tab=settings&show=dbready&dbrefresh=1"
    And "[data-region='catquizlab-dbreadiness']" "css_element" should exist

  Scenario: Without the right to run experiments there are no infrastructure details
    Given the following "users" exist:
      | username | firstname | lastname | email                  |
      | noexec   | No        | Exec     | noexec@example.com     |
    And the following "role assigns" exist:
      | user   | role    | contextlevel | reference |
      | noexec | manager | System       |           |
    And the following "permission overrides" exist:
      | capability                | permission | role    | contextlevel | reference |
      | local/catquizlab:execute  | Prohibit   | manager | System       |           |
    And I log in as "noexec"
    When I visit "/local/catquizlab/index.php?tab=settings"
    Then "[data-region='catquizlab-dbreadiness-fold']" "css_element" should not exist
    And "[data-region='catquizlab-dbreadiness']" "css_element" should not exist
    And "[data-action='catquizlab-dbrefresh']" "css_element" should not exist
    And I should not see "Database readiness"

  @javascript @accessibility
  Scenario: The settings' readiness for the workers meets the accessibility rules, in English and in German
    # Before the user: from Moodle 5 on a user's language is cleaned against the installed ones when the user is made.
    Given the German language is installed
    And the following "users" exist:
      | username | firstname | lastname | email           | lang |
      | leiterin | Lea       | Leiterin | lea@example.com | de   |
    And the following "role assigns" exist:
      | user     | role    | contextlevel | reference |
      | leiterin | manager | System       |           |
    And I log in as "admin"
    When I visit "/local/catquizlab/index.php?tab=settings"
    And I click on "summary" "css_element" in the "[data-region='catquizlab-dbreadiness-fold']" "css_element"
    Then I should see "Database readiness" in the "[data-region='catquizlab-dbreadiness']" "css_element"
    And the page should meet accessibility standards
    And I log out
    And I log in as "leiterin"
    When I visit "/local/catquizlab/index.php?tab=settings"
    And I click on "summary" "css_element" in the "[data-region='catquizlab-dbreadiness-fold']" "css_element"
    Then I should see "Datenbank-Bereitschaft" in the "[data-region='catquizlab-dbreadiness']" "css_element"
    And I should see "Neu lesen"
    And the page should meet accessibility standards
    When I click on "Neu lesen" "button" in the "#region-main" "css_element"
    Then I should see "Datenbank-Bereitschaft" in the "[data-region='catquizlab-dbreadiness']" "css_element"

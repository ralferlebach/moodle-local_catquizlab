@local @local_catquizlab
Feature: The engine's prior population minimum is said where experiments are prepared and followed (#193)
  In order to know why runs can stand still in a simulation
  As an operator
  I need a warning with the value and the way to the engine's setting, and nothing when it is 0

  Background:
    Given the following config values are set as admin:
      | population_minimum | 50 | local_catquiz |

  Scenario: An administrator sees the warning with the link, and it is gone once the minimum is 0
    Given I log in as "admin"
    When I visit "/local/catquizlab/runs.php"
    Then I should see "prior population of at least 50" in the "[data-region='catquizlab-population-notice']" "css_element"
    And "Change the engine's prior population minimum" "link" should exist
    When I visit "/local/catquizlab/index.php?tab=setup"
    Then I should see "prior population of at least 50"
    When I visit "/local/catquizlab/index.php?tab=experiments"
    Then I should see "prior population of at least 50"
    When I follow "Change the engine's prior population minimum"
    Then I should see "Minimum population for start value and prior"
    And the following config values are set as admin:
      | population_minimum | 0 | local_catquiz |
    When I visit "/local/catquizlab/runs.php"
    Then "[data-region='catquizlab-population-notice']" "css_element" should not exist

  Scenario: Somebody who may not change the setting is told whom to ask
    Given the following "users" exist:
      | username | firstname | lastname | email            |
      | operator | Otto      | Operator | otto@example.com |
    And the following "roles" exist:
      | shortname | name     | archetype |
      | laboper   | Operator |           |
    And the following "permission overrides" exist:
      | capability               | permission | role    | contextlevel | reference |
      | local/catquizlab:manage  | Allow      | laboper | System       |           |
      | local/catquizlab:view    | Allow      | laboper | System       |           |
      | local/catquizlab:execute | Allow      | laboper | System       |           |
    And the following "role assigns" exist:
      | user     | role    | contextlevel | reference |
      | operator | laboper | System       |           |
    When I log in as "operator"
    And I visit "/local/catquizlab/runs.php"
    Then I should see "Ask the site administration to change the engine's prior population minimum."
    And "Change the engine's prior population minimum" "link" should not exist

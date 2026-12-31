@local @local_catquizlab
Feature: Pausing, stopping and resuming all execution (#194)
  In order to hold every experiment at once without losing anything
  As an operator with the global capability
  I need to pause, stop and resume all execution, with a preview before a stop and a resume

  Background:
    Given the following "local_catquizlab > experiment" exists:
      | name | Behat held |
    And I log in as "admin"

  Scenario: A pause keeps new start orders and starts nothing; a resume hands them back
    When I visit "/local/catquizlab/runs.php"
    Then I should see "All experiments" in the "[data-region='catquizlab-globalcontrol']" "css_element"
    When I set the field "Reason (optional, recorded in the audit log)" to "Behat maintenance"
    And I press "Pause all"
    Then I should see "All execution is paused. Sittings being played run to their end."
    And I should see "Behat maintenance"
    When I visit "/local/catquizlab/runs.php"
    And I press "Resume all …"
    Then I should see "Resume all execution"
    And I should see "Runs held by their circuit breaker or paused on their own stay held."
    And "[data-region='catquizlab-dbreadiness']" "css_element" should exist
    When I press "Resume all execution"
    Then I should see "All execution resumes."
    And "Pause all" "button" should exist

  Scenario: A stop shows what it concerns first and cancels nothing
    Given the experiment "Behat held" has been expanded into runs
    When I visit "/local/catquizlab/runs.php"
    And I press "Stop all …"
    Then I should see "Stop all execution"
    And I should see "What the stop concerns"
    And I should see "Nothing is cancelled or deleted"
    When I press "Stop all execution"
    Then I should see "All execution is stopped."
    And "Resume all …" "button" should exist
    And "Pause all" "button" should not exist

  Scenario: Without the global capability there is nothing to operate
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
    And all execution is paused
    And I log out
    And I log in as "operator"
    When I visit "/local/catquizlab/runs.php"
    Then I should see "All experiments" in the "[data-region='catquizlab-globalcontrol']" "css_element"
    And "Resume all …" "button" should not exist
    And "Stop all …" "button" should not exist

@local @local_catquizlab @javascript
Feature: Operating the lab safely in the browser: global control, load guard, readiness and Continue (#194, #189, #182, #186)
  In order to operate the lab without surprises
  As an operator, and as a person who may manage experiments but neither run them nor operate all execution
  I need the controls to confirm what they do, to refuse forged requests and to tell me in my language what holds

  Background:
    # Before the users: from Moodle 5 on a user's language is cleaned against the installed ones when the user is made.
    Given the German language is installed
    And the following "local_catquizlab > experiment" exists:
      | name | Behat operated |
    And the following "users" exist:
      | username | firstname | lastname | email              | lang |
      | viewer   | Vera      | Viewer   | vera@example.com   | en   |
      | leiterin | Lea       | Leiterin | lea@example.com    | de   |
    And the following "roles" exist:
      | shortname | name     | archetype |
      | labview   | Lab view |           |
    And the following "permission overrides" exist:
      | capability               | permission | role    | contextlevel | reference |
      | local/catquizlab:view    | Allow      | labview | System       |           |
      | local/catquizlab:manage  | Allow      | labview | System       |           |
    And the following "role assigns" exist:
      | user     | role    | contextlevel | reference |
      | viewer   | labview | System       |           |
      | leiterin | manager | System       |           |

  # #194 DoD03: a request that does not come from the page's own confirmed form changes nothing.
  Scenario: A direct request without the session key or without the global capability changes nothing
    Given all execution is stopped
    And I log in as "admin"
    And I visit "/local/catquizlab/runs.php"
    When I send the global control action "resume" without the sesskey
    Then the last direct request should have been refused for the session key
    And all execution should be stopped
    When I send the global control action "resume" with a wrong sesskey
    Then the last direct request should have been refused for the session key
    And all execution should be stopped
    And I log out
    When I log in as "viewer"
    And I visit "/local/catquizlab/runs.php"
    Then I should see "All experiments" in the "[data-region='catquizlab-globalcontrol']" "css_element"
    And "Resume all …" "button" should not exist
    And "Stop all …" "button" should not exist
    When I send the global control action "resume" with the sesskey
    Then the last direct request should have been refused for the missing capability
    And all execution should be stopped
    When I send the global control action "pause" with the sesskey
    Then the last direct request should have been refused for the missing capability
    And all execution should be stopped

  # #194 DoD03: confirmation, status, German, a phone's width, accessibility.
  @accessibility
  Scenario: Stop and resume in German on a phone's width, each confirmed, each said
    Given I change viewport size to "mobile"
    And I log in as "leiterin"
    When I visit "/local/catquizlab/runs.php"
    Then I should see "Alle Experimente" in the "[data-region='catquizlab-globalcontrol']" "css_element"
    And the page should meet accessibility standards
    When I press "Alles stoppen …"
    Then I should see "Gesamte Ausführung stoppen"
    And I should see "Was der Stopp betrifft"
    And all execution should be running
    And the page should meet accessibility standards
    When I press "Gesamte Ausführung stoppen"
    Then I should see "Die gesamte Ausführung ist gestoppt."
    And all execution should be stopped
    When I press "Alles fortsetzen …"
    Then I should see "Gesamte Ausführung fortsetzen"
    And all execution should be stopped
    # #182 DoD03: the resume's decision shows the database's readiness for the whole line, in German.
    And I should see "Datenbank-Bereitschaft" in the "[data-region='catquizlab-dbreadiness']" "css_element"
    And "[data-region='catquizlab-dbreadiness'] tr[data-status] .badge" "css_element" should exist
    And the page should meet accessibility standards
    When I press "Gesamte Ausführung fortsetzen"
    Then I should see "Die gesamte Ausführung wird fortgesetzt."
    And all execution should be running

  # #189 DoD03: the load guard for an operator — limits, its count, the native indicators with units, unknown said as
  # unknown — and for a viewer without the right to run: no infrastructure details.
  @accessibility
  Scenario: The load guard is explained to an operator and kept from a viewer
    Given I log in as "admin"
    When I visit "/local/catquizlab/runs.php"
    And I click on "Operation & settings" "text" in the "#catquizlab-operations" "css_element"
    And I click on "Load guard" "text" in the "[data-region='catquizlab-loadguard']" "css_element"
    Then I should see "Native load indicators" in the "[data-region='catquizlab-native-load']" "css_element"
    And I should see "Database" in the "[data-region='catquizlab-native-load']" "css_element"
    And I should see "PHP cost of these figures" in the "[data-region='catquizlab-native-load']" "css_element"
    And I should see "Diagnostic only: the guard and the claim do not use these figures." in the "[data-region='catquizlab-native-load']" "css_element"
    And the page should meet accessibility standards
    And I log out
    When I log in as "viewer"
    And I visit "/local/catquizlab/runs.php"
    Then "[data-region='catquizlab-native-load']" "css_element" should not exist
    And "[data-region='catquizlab-loadguard-release']" "css_element" should not exist

  Scenario: The load guard in German
    Given I log in as "leiterin"
    When I visit "/local/catquizlab/runs.php"
    And I click on "Betrieb & Einstellungen" "text" in the "#catquizlab-operations" "css_element"
    And I click on "Lastschutz" "text" in the "[data-region='catquizlab-loadguard']" "css_element"
    Then I should see "Native Lastindikatoren" in the "[data-region='catquizlab-native-load']" "css_element"
    And I should see "Nur zur Diagnose" in the "[data-region='catquizlab-native-load']" "css_element"

  # #182 DoD03: the database's readiness before a start (the batch start of experiments chosen in the library), read
  # again on request, in English and German, with the accessibility rules; and on the settings page for the workers
  # (scenarios of db_readiness.feature).
  @accessibility
  Scenario: The start shows the database's readiness before the decision and reads it again
    Given I log in as "admin"
    When I open the batch start of "Behat operated"
    Then I should see "Start several experiments"
    And "[data-region='catquizlab-dbreadiness']" "css_element" should exist
    And I should see "Database readiness" in the "[data-region='catquizlab-dbreadiness']" "css_element"
    And "[data-region='catquizlab-dbreadiness'] tr[data-status] .badge" "css_element" should exist
    And the page should meet accessibility standards
    When I click on "Read again" "button" in the "#region-main" "css_element"
    Then I should see "Start several experiments"
    And "[data-region='catquizlab-dbreadiness']" "css_element" should exist

  Scenario: The start's readiness in German
    Given I log in as "leiterin"
    When I open the batch start of "Behat operated"
    Then I should see "Mehrere Experimente starten"
    And I should see "Datenbank-Bereitschaft" in the "[data-region='catquizlab-dbreadiness']" "css_element"
    And I should see "Neu lesen"

  # #186 DoD04: the Continue — refused without the session key, while all execution is stopped, and without the right to
  # run; the page itself in German (#186 AK01's button) on a phone's width.
  Scenario: The Continue is refused without the session key, without the right to run and while all is stopped
    Given the experiment "Behat operated" has been expanded into runs
    And the runs of "Behat operated" are being played
    And the first run of "Behat operated" is paused on its own
    And I log in as "admin"
    And I visit "/local/catquizlab/runs.php"
    When I send the continue of "Behat operated" without the sesskey
    Then the last direct request should have been refused for the session key
    Given all execution is stopped
    When I send the continue of "Behat operated" with the sesskey
    Then the last direct request should say "All execution is stopped by an operator. Resume all execution first."
    And I log out
    When I log in as "viewer"
    And I visit "/local/catquizlab/runs.php"
    Then "[data-action='catquizlab-continueexperiment']" "css_element" should not exist
    When I send the continue of "Behat operated" with the sesskey
    Then the last direct request should have been refused for the missing capability

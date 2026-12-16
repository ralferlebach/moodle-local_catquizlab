@local @local_catquizlab @_file_upload
Feature: Importing several definitions from an archive and starting several experiments together (#195)
  In order to run a prepared series of studies without one import and one start each
  As an operator
  I need to import a ZIP of definitions with a preview, and start chosen experiments with one confirmation

  Background:
    Given the following "local_catquizlab > experiment" exists:
      | name | Behat existing |
    And I log in as "admin"

  @javascript
  Scenario: An archive is previewed entry by entry and only the chosen definitions are imported
    When I visit "/local/catquizlab/import.php"
    And I upload "local/catquizlab/tests/fixtures/archive_three.zip" file to "Definition file" filemanager
    And I press "Check file"
    Then I should see "Definitions in the archive"
    And I should see "3 importable, 1 not importable"
    And I should see "study/alpha.json" in the "[data-region='catquizlab-archive-entries']" "css_element"
    And I should see "Not importable" in the "[data-region='catquizlab-archive-entries']" "css_element"
    And I should see "Behat existing" in the "[data-region='catquizlab-archive-entries']" "css_element"
    And the field "Import gamma.json as" matches value "Keep the original and add a new version"
    When I set the field "Import gamma.json as" to "Do not import"
    And I press "Import the chosen definitions"
    Then I should see "Not every entry is imported. Confirm the partial import to go on."
    When I set the field "Import gamma.json as" to "Do not import"
    And I set the field "I import only part of the archive (some entries are left out or not importable)." to "1"
    And I press "Import the chosen definitions"
    Then I should see "What was imported"
    And I should see "Imported" in the "study/alpha.json" "table_row"
    And I should see "Not imported" in the "gamma.json" "table_row"
    And the experiment "Archive alpha" should not be in the line
    And the experiment "Archive beta" should not be in the line
    When I follow "Start the imported experiments …"
    Then I should see "Start several experiments"
    And I should see "Archive alpha" in the "[data-region='catquizlab-batch-preview']" "css_element"
    And I should see "Archive beta" in the "[data-region='catquizlab-batch-preview']" "css_element"
    When I press "Start 2 experiment(s)"
    Then I should see "2 experiment(s) accepted into the line."
    And the experiment "Archive alpha" should be in the line
    And the experiment "Archive beta" should be in the line

  @javascript
  Scenario: An unsafe archive is refused whole
    When I visit "/local/catquizlab/import.php"
    And I upload "local/catquizlab/tests/fixtures/archive_unsafe.zip" file to "Definition file" filemanager
    And I press "Check file"
    Then I should see "The archive contains a path outside itself"
    And "Import the chosen definitions" "button" should not exist

  @javascript
  Scenario: Experiments chosen in the library are started together while all execution is paused
    Given the following "local_catquizlab > experiment" exists:
      | name | Behat second |
    And all execution is paused
    When I navigate to "Reports > CAT experiment suite" in site administration
    And I set the field "Select Behat existing" to "1"
    And I set the field "Select Behat second" to "1"
    And I press "Start selected …"
    Then I should see "All execution is paused. The experiments are accepted into the line now"
    When I press "Start 2 experiment(s)"
    Then I should see "2 experiment(s) accepted into the line. All execution is paused: they start when it is resumed."
    And the experiment "Behat existing" should be in the line
    And the experiment "Behat second" should be in the line

  @javascript
  Scenario: No start order is taken while all execution is stopped
    Given all execution is stopped
    When I navigate to "Reports > CAT experiment suite" in site administration
    And I set the field "Select Behat existing" to "1"
    And I press "Start selected …"
    Then I should see "All execution is stopped by an operator."
    And "Start 1 experiment(s)" "button" should not exist
    And "Start 0 experiment(s)" "button" should not exist
    And the experiment "Behat existing" should not be in the line

  Scenario: A batch start names each experiment in the order it will run
    Given the following "local_catquizlab > experiment" exists:
      | name | Behat third |
    When I open the batch start of "Behat third, Behat existing"
    Then I should see "1" in the "Behat third" "table_row"
    And I should see "2" in the "Behat existing" "table_row"
    # The database's readiness, judged as for a single start (#182).
    And "[data-region='catquizlab-dbreadiness']" "css_element" should exist
    When I press "Start 2 experiment(s)"
    Then I should see "2 experiment(s) accepted into the line."
    And the experiment "Behat third" should be in the line
    When I open the batch start of "Behat third"
    Then I should see "Yes" in the "Behat third" "table_row"
    When I press "Start 1 experiment(s)"
    Then I should see "1 experiment(s) accepted into the line."

  Scenario: A batch start while all execution is paused accepts, while stopped refuses
    Given the following "local_catquizlab > experiment" exists:
      | name | Behat second |
    And all execution is paused
    When I open the batch start of "Behat existing, Behat second"
    Then I should see "All execution is paused. The experiments are accepted into the line now"
    When I press "Start 2 experiment(s)"
    Then I should see "they start when it is resumed"
    And the experiment "Behat second" should be in the line
    Given all execution is stopped
    And the following "local_catquizlab > experiment" exists:
      | name | Behat late |
    When I open the batch start of "Behat late"
    Then I should see "All execution is stopped by an operator."
    And I should see "all execution is stopped" in the "Behat late" "table_row"
    And "Start 1 experiment(s)" "button" should not exist
    And "Start 0 experiment(s)" "button" should not exist
    And the experiment "Behat late" should not be in the line

  @javascript
  Scenario: The library's selection works on a narrow screen
    # Opened by its address: on a narrow screen the site administration menu is collapsed and cannot be navigated.
    Given I change the window size to "mobile"
    When I visit "/local/catquizlab/index.php"
    And I click on "Select Behat existing" "checkbox"
    And I press "Start selected …"
    Then I should see "Behat existing" in the "[data-region='catquizlab-batch-preview']" "css_element"
    And I should see "Yes" in the "Behat existing" "table_row"

  Scenario: Importing and starting are separate permissions
    Given the following "users" exist:
      | username | firstname | lastname | email            |
      | author   | Ada       | Author   | ada@example.com  |
    And the following "roles" exist:
      | shortname | name   | archetype |
      | labauthor | Author |           |
    And the following "permission overrides" exist:
      | capability                  | permission | role      | contextlevel | reference |
      | local/catquizlab:manage     | Allow      | labauthor | System       |           |
      | local/catquizlab:view       | Allow      | labauthor | System       |           |
      | local/catquizlab:edit       | Allow      | labauthor | System       |           |
    And the following "role assigns" exist:
      | user   | role      | contextlevel | reference |
      | author | labauthor | System       |           |
    And I log out
    And I log in as "author"
    When I visit "/local/catquizlab/import.php"
    Then I should see "Definition file"
    When I visit "/local/catquizlab/index.php?tab=experiments"
    Then I should see "Behat existing"
    And "Start selected …" "button" should not exist
    And "Select Behat existing" "checkbox" should not exist

  @javascript
  Scenario: A forged batch start or import changes nothing (#195 AK05)
    Given the following "local_catquizlab > experiment" exists:
      | name | Behat forged |
    And I am on site homepage
    When I send the batch start of "Behat forged" without the sesskey
    Then the last direct request should have been refused for the session key
    And the experiment "Behat forged" should not be in the line
    When I send the batch start of "Behat forged" with a wrong sesskey
    Then the last direct request should have been refused for the session key
    And the experiment "Behat forged" should not be in the line
    When I send an archive import without the sesskey
    Then the last direct request should have been refused for the session key
    When I send an archive import with a wrong sesskey
    Then the last direct request should have been refused for the session key
    And there should be 0 experiments named "Archive alpha"
    # With the session key but without the right to start: refused for the capability, nothing in the line.
    Given the following "users" exist:
      | username | firstname | lastname | email            |
      | author   | Ada       | Author   | ada@example.com  |
    And the following "roles" exist:
      | shortname | name   | archetype |
      | labauthor | Author |           |
    And the following "permission overrides" exist:
      | capability                  | permission | role      | contextlevel | reference |
      | local/catquizlab:manage     | Allow      | labauthor | System       |           |
      | local/catquizlab:view       | Allow      | labauthor | System       |           |
      | local/catquizlab:edit       | Allow      | labauthor | System       |           |
    And the following "role assigns" exist:
      | user   | role      | contextlevel | reference |
      | author | labauthor | System       |           |
    And I log out
    And I log in as "author"
    And I am on site homepage
    When I send the batch start of "Behat forged" with the sesskey
    Then the last direct request should have been refused for the missing capability
    And the experiment "Behat forged" should not be in the line

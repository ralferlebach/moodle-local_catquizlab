@local @local_catquizlab
Feature: The global control, the batch start and the population warning in German (#194, #195, #193)
  In order to operate the lab in my language
  As a German-speaking manager
  I need the new controls and messages in German

  Background:
    Given the German language is installed
    And the following "users" exist:
      | username | firstname | lastname | email          | lang |
      | leiterin | Lea       | Leiterin | lea@example.com | de   |
    And the following "role assigns" exist:
      | user     | role    | contextlevel | reference |
      | leiterin | manager | System       |           |
    And the following "local_catquizlab > experiment" exists:
      | name | Behat deutsch |
    And the following config values are set as admin:
      | population_minimum | 50 | local_catquiz |
    And the following config values are set as admin:
      | lang | de |

  Scenario: Pausieren, Warnung und Sammelstart auf Deutsch
    When I log in as "leiterin"
    And I visit "/local/catquizlab/runs.php"
    Then I should see "Alle Experimente" in the "[data-region='catquizlab-globalcontrol']" "css_element"
    And I should see "Prior-Population ab 50" in the "[data-region='catquizlab-population-notice']" "css_element"
    When I press "Alles pausieren"
    Then I should see "Die gesamte Ausführung ist pausiert."
    When I open the batch start of "Behat deutsch"
    Then I should see "Mehrere Experimente starten"
    And I should see "Die gesamte Ausführung ist pausiert. Die Experimente werden jetzt in die Warteschlange aufgenommen"
    When I press "1 Experiment(e) starten"
    Then I should see "1 Experiment(e) in die Warteschlange aufgenommen."
    And the experiment "Behat deutsch" should be in the line

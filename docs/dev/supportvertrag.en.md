# Support contract: which versions have been checked (#204)

[Deutsch](supportvertrag.md)

Supported is what the CI plays for every release, each combination with all unit tests on both databases:

| Moodle | PHP | MariaDB | PostgreSQL |
|---|---|---|---|
| 4.5 | 8.2, 8.3 | 10.11 | 16 |
| 5.2 | 8.3 | 10.11 | 16 |
| 5.3 | 8.3, 8.4 | 11.4 | 17 |

Behat, the upgrade from 0.7.60, the interface and the real worker are played on all three Moodle versions.

| Unconfirmed | Why | What happens there |
|---|---|---|
| Moodle 5.0 | no longer supported by Moodle; taken out of the CI | can be installed, without a warning |
| Moodle 5.1 | not part of the CI | can be installed, without a warning |
| PHP 8.1 | out of support since 31.12.2025; Moodle 4.5 still accepts it | can be installed, without a warning |
| Other databases (MySQL, Aurora, SQL Server) | not part of the CI | can be installed, as far as Moodle allows |

"Unconfirmed" means not supported, because nobody has checked it. It is not known to fail, and nothing is promised. Moodle cannot be told:
`supported` in `version.php` names a range from one version to another (`[405, 503]`), and no version in between can be taken out
of it. For research data, use a combination of the first table.

The backup and recovery drill (`tools/artifact_drill.sh`) and the
[recovery instructions](sicherung-wiederherstellung.en.md) apply to the first table as well.

`test_docs_contract.py` compares this page, the German one, the README, `version.php` and the matrices of both CI workflows. Whoever
adds a version to the CI or takes one out has to change all of them, or the CI is red.

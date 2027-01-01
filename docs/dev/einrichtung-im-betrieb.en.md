# Setting runs up while others are played

[Deutsch](einrichtung-im-betrieb.md)

Finding of 29.12.2026 on CLARA: an experiment with five runs was started. Two runs were stopped after HTTP 500, with the message "The
course module of the activity is not there", and 14 setups failed. No course module was missing. Fixed with build 2026123000.

## Cause

All runs add their activity to the same course. Moodle does so in one transaction, and inside it works out every grade of the course
again. The course holds every simulated person who ever finished a test. On CLARA a setup therefore took 400 to 575 s and some 720,000
database queries. Two things happened meanwhile:

1. **Every page of the course answered with HTTP 500.** The recalculation reads the course structure and puts it into the shared cache,
   with the new activity that only this transaction can see until it ends. After a rollback the error stayed until something in the
   course changed again.
2. **Other setups failed.** The course's row was locked that long; they waited 50 s for it ("Lock wait timeout exceeded") and were
   later tried again at the same time.

A wrong classification came on top: Moodle's "Invalid course module ID" counted as permanent. The sittings were held at once, the run
after the third.

## Fix

| Where | What |
|---|---|
| `test_provisioner::add_activity()` | The grades are not worked out again when the activity is added, as Moodle's own form puts it off where there are many. Setups add their activities one after the other (lock `local_catquizlab_section`, 60 s; busy: tried again). A failed one is rolled back at once. |
| `core_compat::forget_course_structure()` | After a rollback the course structure is read from the database again, no longer from the shared cache. |
| `reason_catalog::confirmed()` | "Course module not there" stands only when the run's activity is really gone. Otherwise it is a server error, and the sitting is tried again. |
| `worker/run_attempt.js`, `gotoSettle()` | When a page answers with HTTP 5xx, the worker opens it again after 2, 5, 10 and 20 s before it reports a failure. Nothing has been clicked by then. |

## Reproduced

MariaDB 10.11, Moodle 4.5, a course with 5,000 graded people and some 35 activities. Four cron processes set up five runs while four
people open the activity of another run:

| | before | after |
|---|---|---|
| Pages with HTTP 500 | 420 of 567 | 0 of 2,255 (three rounds) |
| Failed setups | 1 of 5 | 0 of 16 |
| Time of a setup | 21 to 55 s | 1.6 to 6.3 s |

## What remains

- **Gradebook of the lab's course:** its totals are out of date after a setup. Moodle works them out when somebody opens the gradebook,
  on Moodle 5.2 and 5.3 in the background as well. With many people that takes minutes. The lab does not read its results from there.
- **Courses with at most 100 grades:** Moodle still calculates while adding, in fractions of a second. A page opened at that very moment
  can still fail; the worker opens it again.

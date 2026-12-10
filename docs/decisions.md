# Design decisions

Decisions agreed on 23/09/2026 when reviewing the scoping document ("CPD logbook plugin —
scoping", 24/09/2026). Where this file and the scoping document differ, this file wins.

## Decisions

1. **Targets are fully configurable.** The scoping document assumed per-category targets per
   triennium. The Medical Board standard since 2023 is annual, with a combined minimum across
   Reviewing Performance and Measuring Outcomes. Targets therefore support a minimum per
   category, a minimum across a group of categories, and an overall total, with periods of any
   length (annual or triennial).
2. **Approval is by a designated site-level role.** `local/cpdlog:approve` stays at system
   context; SCCA assigns it to a named approver role. Course-specific approvers are out of scope.
3. **Cohort target conflicts go to a staff conflict list.** When a member belongs to more than
   one cohort with targets for the same period, the conflict is listed for staff, who choose
   which cohort's targets apply to that member, or none. The choice is recorded. Until it is
   made, only the all-members targets apply.
   - **Cohort targets add on to the all-members targets** (agreed 24/09/2026). Everyone is
     measured against the all-members targets; a member's cohort adds its own targets rather
     than replacing them. A choice only counts while the conflict remains and the chosen cohort
     is still one of the member's. Otherwise it is ignored: the member reappears on the conflict
     list, or, once down to a single cohort with targets, gets that cohort's targets even if
     staff had chosen none.
4. **Reversal is a status.** A final `reversed` status is added. Reversing an approved entry
   keeps the original visible and fires `entry_reversed`; only staff can reverse.
5. **Rejected is a stored status.** Rejection sets `rejected` with a reason, so rejections can be
   reported. When the member edits a rejected entry it returns to `draft`.
6. **Past enrolments.** Course validity accepts current, suspended or expired enrolments via
   `is_enrolled()`, and falls back to course completion records for fully unenrolled members.
7. **Schema additions.** `evidencerequired` on categories; a course name snapshot on each entry
   so entries stay readable if the course is deleted; a unique index on (`source`,
   `externalref`) so an iMIS row cannot be imported twice.
8. **Later tables arrive by upgrade.** The reminder log, sync retry state and events cache are
   added in their own phases through `db/upgrade.php`. The upcoming-events feature is
   configurable (on/off, with its source isolated behind its own class) so it keeps working, or
   can be switched off, if SCCA moves away from iMIS.
9. **Date storage.** Period end dates are stored as the start of the following day (exclusive)
   and compared with `<`, so the last day is inclusive and DST in Australia/Sydney cannot shift
   a boundary. Periods may not overlap.
10. **Evidence files live in the system context** (filearea `evidence`, itemid = entry id), not
    the member's user context, so deleting an account does not silently delete compliance
    evidence. Retention is handled by the privacy provider.
11. **CI runs on pull requests and `main` only** (no schedule) while the repo is private.

12. **CPD records are never deleted automatically; deletion is manual** (agreed 24/09/2026). The
    privacy provider exports a member's CPD data but its delete functions deliberately do nothing,
    so approved deletion requests, expired-context clean-up and account deletion leave entries,
    evidence and approval history in place. Staff should reject or hand-process CPD deletion
    requests in the data privacy tool. Phase 5 adds a staff tool to delete a member's CPD records,
    behind its own capability (`local/cpdlog:deletedata`, RISK_DATALOSS, no default roles), with a
    typed confirmation, an audit event, a queued task and a settings kill-switch.
13. **Entries are logged against a course.** As the scoping document says, members log CPD
    against courses they are or were enrolled in, or have completed; only iMIS-origin rows have no
    course. The course name is snapshotted on the entry.

14. **Evidence files** are stored in the system context (file area `evidence`, item id = entry id,
    per decision 10): up to 5 PDF, Word or image files per entry, within the site's upload size
    limit. They are served only by `local_cpdlog_pluginfile()`, which loads the entry and allows its
    owner or holders of `local/cpdlog:viewall` or `local/cpdlog:approve` (approvers need the
    evidence to review), answers "not found" otherwise, and always forces a download. Evidence
    changes only while the member can edit the entry, and deleting a draft deletes its files.
15. **Approval rules** (agreed 25/09/2026). Approvers review submitted entries in an approval
    queue, oldest submission first.
    - Rejecting and reversing both require a reason, which the member sees in their logbook and
      in the notification.
    - Approvers can never review or reverse their own entries; another approver must.
    - Entries in a closed period cannot be reviewed or reversed until the period is reopened.
    - Approved entries are listed on the queue's second tab, newest approval first, where an
      approver can reverse one. Reversal is final (decision 4): the entry stays in the member's
      logbook as reversed, keeps its original approval on record, and cannot be edited or
      approved again.
    - Approvers can tick up to 50 entries on a page and approve them together, after a
      confirmation. Rejection is one entry at a time, because each needs its own reason.
    - Notifications (popup and email by default, adjustable in each person's notification
      preferences): members hear when an entry is approved, rejected or reversed, and every
      approver except the member hears when an entry is submitted.
    - If two approvers act on the same entry at once, only the first action counts.
16. **Progress and reporting** (agreed 26/09/2026).
    - Only approved hours count towards a target. Submitted hours waiting for review are shown
      beside them as pending. Drafts, rejected and reversed entries never count; approved iMIS
      entries count like any other.
    - Members see their progress at the top of _My CPD logbook_: one bar per applicable target for
      the current period (or the latest to have started), with a picker for other periods.
    - Staff report through two Report Builder sources: _CPD entries_ (one row per entry) and _CPD
      progress_ (one row per member per applicable target). The progress source covers members who
      logged CPD in the period or belong to a cohort with targets there, and works out the hours in
      SQL with the same rules as the member's page; a test checks the two agree.
    - Both sources can be filtered by cohort (a member of any chosen cohort, listed once) and by
      custom user profile field, as well as by period, category, status and target met.
    - Installing or upgrading adds a starting report for each source, _CPD entries_ and _CPD
      progress by member_, shown to the _CPD staff_ audience: users with `local/cpdlog:viewall`.
17. **Deleting a member's CPD data** (agreed 04/10/2026; the tool promised in decision 12).
    - Staff with `local/cpdlog:deletedata` (RISK_PERSONAL and RISK_DATALOSS, no default roles) delete
      one member at a time, found by exact username or email address. The page shows what would go,
      and the member's username must be typed to confirm.
    - Members whose Moodle accounts are already deleted can be found too (agreed 04/10/2026), by
      original username, original email address or user ID, matched against what Moodle keeps
      after scrambling the account. Their user ID is typed to confirm.
    - An identifier must match exactly one account, active or deleted, or nothing is found.
    - A deletion removes everything about the member: entries in every status, evidence files and
      the cohort choices made for them. Where the member acted as staff, their name is cleared from
      other members' records (reviewer, reverser, last editor, chooser), which are kept.
    - Deletions are queued and run by an adhoc task in one transaction, so a failure leaves them
      queued for a retry. While one is queued for a member, no other can be queued for them.
    - The site setting _Allow CPD data deletion_ (off by default) is the kill-switch: while it is off,
      no deletion can be queued and a queued one is cancelled instead of run.
    - Each deletion fires `member_data_deleted` and is kept in a register (`local_cpdlog_deletion`)
      listed on the same page: member, requested by, when, status and what was removed. The privacy
      provider declares and exports the register.
18. **CPD from the image blog** (agreed 04/10/2026). Hours awarded by `local_imageblog` for its
    clinical cases (diagnosis, best-diagnosis bonus and reading the outcome) count in the logbook.
    - The logbook pulls them: a scheduled task every 15 minutes reads the image blog's
      `local_imageblog_case_cpd` table, so the image blog needs no change and works without the
      logbook. The task and its settings exist only when the image blog is installed.
    - Each award becomes an **approved** entry with source `imageblog` and reference
      `postid:userid:reason`, so re-running updates rather than duplicates. No course is recorded;
      the course name reads _Image blog_. Entries are read-only.
    - The category is a setting (default Educational activities, EA) applying to new entries. Only
      enabled categories are offered or used; a disabled choice falls back to EA.
    - The first run imports **past awards**. Awards outside every period wait for a period.
    - The image blog owns the hours: changed hours are followed, a withdrawn award reverses its
      entry, and a returning award approves it again with its new date and period (or waits for a
      period, like a new award).
    - Awards that existed when a member's CPD data was deleted are never copied back. The deletion
      records the member's highest award id, because the image blog re-stamps an award's time
      whenever it refreshes it (for example when the outcome is read again). Nothing is copied while
      a deletion is queued, and each member's awards are copied under the same lock that queuing a
      deletion takes.

19. **Calendar and reminders** (agreed 09/10/2026; phase 8, part 1).
    - Each period has two site calendar events owned by the plugin (component `local_cpdlog`,
      instance = period id, told apart by `uuid`): its first day ("opens") and last day ("closes").
      The period persistent keeps them in step on create, update and delete; upgrade step
      2026100900 adds them for existing periods. Only users with `local/cpdlog:viewown` see them,
      and nobody can edit them in the calendar.
    - A daily task reminds members with a target not yet met, at the days before the last day set
      in _Reminder days_ (default 60, 14). On each run the smallest point already reached applies,
      so a late start sends one reminder, not several. Members are counted as in decision 16.
    - `local_cpdlog_reminder` logs each reminder (member, period, point) so none repeats. It is
      not a CPD record: privacy deletion requests and the staff deletion tool remove it, while the
      provider still leaves CPD entries in place (decision 12).
    - Day counts use calendar days in the site timezone, so DST does not move a reminder.

20. **External activities** (agreed 09/10/2026). A category can allow external activities
    (`allowexternal`). In such a category a member may choose "External activity" instead of a
    course and give the activity name and provider (`activityname`, `provider`; no course). External
    entries always need at least one evidence file to be submitted, whatever the category's own
    evidence setting, and go through the normal approval queue. An existing external entry stays
    valid if its category later stops accepting new ones. Duplicate warnings match external
    activities on their name.

21. **CPD from course completions, released by staff** (agreed 09/10/2026, release checklist
    agreed 10/10/2026, multi-category 10/12/2026). A locked "CPD hours" number course custom field
    per CPD category, in a "CPD logbook" field category, says which courses award CPD and how much
    in each, so one course can award several categories at once (for example 16 hours Educational
    Activities, 4 Reviewing Performance, 12 Measuring Outcomes). Nothing is added automatically:
    completions (past ones included) wait on the course's release checklist, where an approver
    releases them, creating one approved entry per awarded category on the completion date with the
    approver as reviewer and the member told in a single notice listing every category awarded (not
    one notice per category; agreed 10/12/2026), or excludes them. Each entry is keyed by its
    category (`completion:<courseid>:<userid>:c<categoryid>`), so a category added to a course after
    an earlier release is never imported twice. `local_cpdlog_completion` records each decision
    (released or excluded, by whom, when), so a completion is released at most once, even if its
    entries are later deleted, and an excluded one can still be released later. The deletion tool
    clears a member's rows and its guard (completions before a deletion, or while one is queued)
    stops them being offered again. Approvers get a daily notice only when new completions are
    waiting. Each field is keyed by its category's id, so a rename never loses a course's value; the
    fields only grow, because a category is disabled, not deleted, and its field is then kept but
    awards nothing. (Until 10/12/2026 a single `cpdlog_hours` number and `cpdlog_category` select
    pair allowed only one category per course; an upgrade step moved each course's value into the
    matching per-category field.) A staff page, _CPD courses_, lists the courses that award CPD with
    released and waiting counts.
22. **Moodle App support as a site plugin** (agreed 10/10/2026). The logbook is in the official
    Moodle App's main menu through `db/mobile.php`, not a custom menu item, which is a Premium
    feature and showed the website in a frame the site's headers block. The first release lets
    members view their progress and entries and add, edit, submit and delete entries with
    evidence; approvals stay on the website. The logbook can be viewed offline from the app's
    cache of the last one loaded; changes need a connection. Entries are saved through
    `local_cpdlog_save_entry`, which applies the website form's rules (including evidence before
    submitting) and edits descriptions as plain text, keeping a description it is not sent.
23. **Upcoming CPD** (agreed 19/11/2026; phase 8, part 2). The logbook page and the app's logbook
    show the CPD coming up in a window of calendar days (default 60) from the start of today: the
    start dates of visible courses with _CPD hours_ set, and course events in them and category
    events in their categories. A switch shows _Mine_ (courses the member is actively enrolled in)
    or _Available_ (the rest); the app gets both lists so switching works offline. Moodle is the
    only source for now, behind `local_cpdlog\local\upcoming\source` so iMIS can replace it
    (decision 8). The list, the same for everyone, is kept in an application cache for 15 minutes;
    each member's items are picked out afresh from their enrolments. Settings switch it off and set
    the window and list length.
24. **Upcoming CPD from iMIS** (agreed 19/11/2026; follows decision 23 and the iMIS research
    below). A setting chooses the source: Moodle (default), iMIS or both.
    - Events come from `GET /api/Event` (with the start-date filter, or unfiltered if iMIS refuses
      it), keeping active (`A`), published, non-template events, with CPD hours added up from the
      `EventCPD` rows: `EducationPoints`, `ReviewingPerformancePoints` and `MeasuringOutcomesPoints`
      count as EA, RP and MO. By default only events with CPD hours are listed.
    - The list is the same for everyone. The task `refresh_imis_events` reads it every 15 minutes
      into the application cache, keyed by connection; a page reads iMIS only when there is no list
      or it is a day old.
    - An event is _Mine_ when `GET /api/EventRegistration?EventId=…&PartyId=…` finds a
      registration (404 means none). Each member's answers are cached for 15 minutes, or 5 after a
      failure. _To confirm on sccadev:_ whether cancelled or waitlist-only registrations also
      return a record, and should then not count.
    - The connection is the Membership Bridge's REST connection when it is set (one iMIS API user,
      as each is a paid licence), else the logbook's own settings. The member's iMIS ID is the
      Membership Bridge's `get_imis_id()`, else their ID number. The client is read-only: token from
      `POST /token`, one renewal after a 401, paging, short timeouts, and errors reported without
      request details. The privacy provider declares the iMIS ID sent to iMIS.
25. **Importing CPD history (phase 7)** (agreed 20/11/2026). Read-only: nothing is written to the
    source.
    - **Sources** sit behind `local_cpdlog\local\import\source`: an iMIS IQA (`imis_iqa_source`,
      over the REST connection of decision 24, with an optional member ID as its first prompt) and a
      CSV upload (`csv_source`), so another system can be added later. All sources share one
      mapping in the settings (`mapping`): member ID, a permanent key, the date, hours per logbook
      category (`EA=EducationPoints` lines), and optional title, provider and description. A field
      list helper shows the IQA's or file's columns and an iMIS business object's fields from
      `/api/metadata/{object}`; the `CPDLogbook` fields are still to confirm on sccadev.
    - **Audits** (`auditor`) are run by staff (everyone or one member) or nightly. Each category's
      hours on a record is one candidate, recorded in `local_cpdlog_import_row` with everything the
      import needs: new, existing, changed (listed, never applied), conflict (same member, day,
      category and hours as a non-rejected, non-reversed entry), skipped, or unmatched with a reason.
      Members are matched by the iMIS ID, ID number, username or email, to exactly one active user.
    - **Imports** (`importer`) create approved entries with source `imis` (iMIS) or `import` (CSV)
      and `externalref` = key/category, so the unique index stops a record coming in twice. Closed
      periods are allowed; a record outside every period is unmatched. Staff import a run's new rows
      (queued as an adhoc task) and decide conflicts on a staff list (import anyway, or skip, which
      later audits remember). The deletion tool's guard applies: nothing dated before a member's
      deletion, or while one is queued, is imported.
    - **Nightly** task off by default and in dry run by default. Audits are kept 90 days; decided
      rows are kept. The privacy provider and deletion tool cover both new tables.
26. **Sending approved CPD to iMIS (phase 6)** (agreed 20/11/2026). Off by default, dry run on by
    default.
    - **What:** approved entries with source `moodle` (members' entries and released course
      completions). Entries from iMIS, the image blog or imports are never sent.
    - **Where:** a configurable business object (SCCA's `CPDLogbook`, whose fields came from SCCA's
      member logbook IQA: `ID`, `Ordinal`, `ActivityDate`, `CourseTitle`, `EducationHours`,
      `ReviewingPerformanceHours`, `MeasuringOutcomesHours`, `OriginatingReferenceType`/`Value`,
      `SCCAActivity`), or Activity records (the full typed record, as local_membershipbridge found
      iMIS requires). Moodle's rows carry origin type `MOODLE` and reference `cpdlog:{entry id}`, and
      `SCCAActivity=1` so the member logbook IQA lists them.
    - **When:** the `entry_approved` and `entry_reversed` observers queue the adhoc task
      `push_entry` in the same transaction. A create keeps the row's key (`ID|Ordinal`, or the
      Activity `SEQN`) at once, so a retry never creates a second row. A reversal updates the row
      with 0 hours and a "Reversed:" title; rows are never deleted. Failures are retried up to five
      times, then wait on the staff page, which also shows dry-run bodies and resends.
    - **Loop guard:** the phase 7 audit marks rows Moodle wrote (by key, or by the mapped origin
      column) as already in the logbook.
    - `local_cpdlog_push` holds each entry's iMIS key and last send; the privacy provider declares
      it and the data sent to iMIS. The deletion tool removes Moodle's push records but not iMIS rows.
27. **Freezing CPD into compliance snapshots (phase 7)** (agreed 10/12/2026). The live logbook tally
    is always derived from entries, so it changes when entries are edited, reversed or deleted. A
    snapshot writes a member's approved hours per category down at a moment, as a compliance record
    that never changes. The tally itself is still never stored; a snapshot is a separate, deliberate
    certification kept beside the entries.
    - **What:** one `local_cpdlog_snapshot` row per member, period and category with approved hours;
      a category with none is left out and reads as zero. Built from `progress`, so it counts CPD
      from every source once approved (members' entries, released course completions and iMIS
      imports). The rows of one certification share a userid, periodid, reason and timecreated, and
      are append-only: a later snapshot adds a fresh certification, never changing an earlier one.
    - **When:** automatically when a reporting period is closed (the close action on the periods
      page), freezing every member with approved CPD once — closing, reopening and closing again
      does not refreeze; and on demand from the CPD snapshots page, where staff holding
      `local/cpdlog:manageperiods` freeze a whole period at any time, which is always taken.
    - **Privacy:** the provider declares, lists and exports a member's snapshots, and records the
      staff member who froze each. Like CPD entries (decision 12), snapshots are retained on a
      privacy deletion request and removed only by the staff CPD-data-deletion tool, which deletes a
      member's snapshots alongside their entries.
    - **Not yet:** members do not see their own certified snapshots, and target outcomes (met or not)
      are not frozen; both can follow. The frozen hours are the tally, which can still be read against
      a closed period's (then immutable) targets.

## Schema notes

- `local_cpdlog_target` holds the required hours; `local_cpdlog_target_cat` links the categories
  that count towards it. One linked category is a per-category minimum, several make a combined
  minimum, and none makes an overall total (decision 1).
- `local_cpdlog_cohortchoice` records staff choices for cohort conflicts, one per member per
  period; a null `cohortid` means the all-members targets apply (decision 3).
- The scoping document's `approvedby` / `approvedtime` are `reviewedby` / `timereviewed`, because
  they record whoever last approved *or* rejected the entry. Reversal has its own
  `reversedby` / `timereversed` / `reversalreason` (decision 4).
- `externalref` is nullable; the unique (`source`, `externalref`) index allows many rows without a
  reference while blocking a duplicate iMIS row.
- The maximum hours per entry defaults to 40 as a placeholder until SCCA confirms a value.

## Admin pages (phase 1, part 3)

- Categories, periods and targets are edited through `core\persistent` classes, so validation
  (unique short names, non-overlapping periods, positive hours) is enforced for every caller, not
  only the forms.
- Staff pick a period's last day; it is stored as the start of the following day in the site
  timezone, using calendar arithmetic (`local_cpdlog\local\dates`). Tests cover the 23- and
  25-hour days at Sydney DST changes.
- Target categories are tick boxes rather than an autocomplete, so the form works without
  JavaScript.
- Seed data is the three RACGP categories only. No periods or targets are seeded until SCCA
  confirms its requirements.
- Cohort conflict resolution (decision 3) is in `local_cpdlog\local\target_resolver`,
  which also answers which targets apply to a member; reporting (phase 4) reuses it.

## iMIS research for phases 6 and 7 (19/11/2026)

Findings from the two sibling projects that already talk to SCCA's iMIS: `verzog/wormiss` (a
WordPress iMIS bridge adapted from the Moodle one) and `verzog/moodle-local_membershipbridge`
(the Moodle–iMIS bridge). They are notes for planning, not decisions; items marked _to confirm_
need checking on sccadev.

**Event feed (for upcoming CPD, decision 23).**
- No IQA is needed: wormiss lists upcoming events from the standard Events API,
  `GET /api/Event?StartDateTime=ge:YYYY-MM-DD` (falling back to an unfiltered read if iMIS
  rejects the filter), paged through `HasNext`/`NextOffset`
  (`includes/class-wormiss-rest-client.php`, `includes/class-wormiss-events.php`).
- Useful `EventData` fields: `EventId`, `EventCode`, `Name`, `Description`, `StartDateTime`,
  `EndDateTime`, `Status`, `Location`, `VirtualMeetingUrl`, `Category`, `RegistrationEndDate`,
  `Capacity`, `TemplateState` and `PublishingInformation`. wormiss drops templates, unpublished
  or expired events and events whose status is not active (`A`), and links to
  `/iCore/Events/Event_display.aspx?EventKey={EventId}`.
- Upcoming CPD's iMIS source is built on this (decision 24). The membership bridge's
  event-to-course mapping (`MOODLE_PRODUCTS`, `{EventCode}/REG`) is marked replaceable because of
  a planned program rework, so do not depend on it.

**CPD categories in iMIS.**
- Per-event CPD hours are in the `EventCPD` panel ("CPD Hours"), keyed `EventKey|Ordinal`, with
  decimal `EducationPoints`, `ReviewingPerformancePoints` and `MeasuringOutcomesPoints`
  (`includes/class-wormiss-event-cpd.php`). These match the logbook's EA, RP and MO categories.
- wormiss shows New Zealand names beside the Australian ones: Medical Education, Reviewing
  Practices and Patient Outcomes.
- Each row also has `ProgramLevelRequirements`: addressing health inequities, culturally safe
  practice, maintaining and developing ethical practice, and maintaining and developing
  professionalism (or none). The logbook does not record these yet.
- Neither project holds hour targets; they remain an SCCA question.

**Where member CPD lives in iMIS (to confirm).**
- A business object named `CPDLogbook` exists: wormiss checks it through
  `/api/metadata/CPDLogbook`, but its fields are unknown. It is the likely target for phase 6
  and source for phase 7. Reading that metadata, and one member's rows, on sccadev is the first
  step for both phases.
- The alternative is iMIS `Activity` rows. wormiss writes CPD points to `UNITS` and `UF_4` with
  the credit type in `CATEGORY`. The membership bridge found iMIS rejects a partial Activity body
  with HTTP 500 and accepts only the full record, every column typed (`build_note_body()`), and
  that the Activity columns for credit type, value and dates were never seen over REST.
- iMIS currently derives course credit (CEU) from the product, and about six months of
  vendor-written course completion activity (`MOODLE` and `MOODLENOTE` rows) already exists. A CPD
  push must not count those hours twice, and a phase 7 import must not duplicate completions the
  logbook already releases (decision 21).

**Building blocks to reuse.**
- REST client: `POST {base}/token` (password grant) cached until 60 seconds before expiry, one
  retry after a 401, paging, IQAs through `GET /api/iqa?QueryName=…&Parameter=…` with positional
  prompts (IQAs need "Available via REST API"), and short error reasons from the reply. The base
  URL is the site root without `/api`.
- An audit log of every call with credentials redacted, covered by the privacy provider.
- Member IDs: iMIS `PartyId` = `ID`; at SCCA SAML fills the Moodle ID number with it, read with
  an exactly-one-match rule, and a digits-only check keeps accounts such as `admin` out.
- Safety: every write off and in dry run by default; an empty or failed read never drives
  deletions; per-member locks; retries through adhoc tasks; a read-only connection test script.

**Cautions for sccadev.**
- sccadev was cloned from production and its integrations still point at the production ATS host.
  Check RiSE process automation before any test write.
- Use a dedicated API account with only the RemoteService role; each API user is a paid licence.
- Adding a Yes/No property to a panel that already has rows makes per-row reads and writes of
  those rows fail with HTTP 500.
- Dates are sent as local time with no timezone.

## Licensing note

The plugin is Mode B: GPLv3 or later, copyright 2026 Vernon Spain. It was first written with
the proprietary SCCA (Mode A) headers by mistake, carried over from the case study plugin; they
were replaced on 04/10/2026. Every file carries the standard Moodle GPL boilerplate and the
GPL `@license` tag, the full licence text is in `LICENSE`, and phpcs runs the stock `moodle`
standard, including the boilerplate sniff, with no `.phpcs.xml` overrides.

## Build plan

| Phase | Delivers | Status |
|---|---|---|
| 1. Foundation | Skeleton, CI, schema, capabilities, settings, admin pages, cohort conflicts | Done |
| 2. Capture | Entry form, validation, draft and submit, privacy, evidence upload | Done |
| 3. Approval | Staff queue, approve / reject / reverse, events, message providers | Done |
| 4. Reporting | Member progress page; Report Builder source for staff | Done |
| 5. Privacy and hardening | Full privacy provider, PHPUnit and Behat coverage; staff deletion tool | Done |
| 6. iMIS push | Send approved CPD to iMIS (decision 26); dry run to check on sccadev before switching on | Done |
| 7. iMIS pull | Read-only audit and import of CPD history, conflict list (decision 25); iMIS mapping to confirm on sccadev | Done |
| 8. Calendar and events | Period dates in the calendar, reminders (decision 19); upcoming CPD (decision 23) | Done |
| Image blog | Copy CPD awarded by `local_imageblog` into the logbook | Done |
| Moodle App | Logbook in the app: view offline, log and submit entries (decision 22) | Done |
| External and course CPD | External activities (decision 20); CPD from course completions (decision 21) | Done |

## Still open

- Hour targets and category names SCCA actually uses (needed for seed data).
- Retention position on approved entries under the APPs (delete or anonymise).
- Whether existing CPD history in iMIS must be visible on day one (would bring phase 7 forward).
- The fields of the iMIS `CPDLogbook` business object, and whether phase 6 writes there or to
  `Activity` rows (see the iMIS research above).
- Whether New Zealand members should see the New Zealand category names, and whether the
  logbook should record iMIS program level requirements.

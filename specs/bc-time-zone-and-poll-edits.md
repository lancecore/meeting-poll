# BC Time Zone and Safe Poll Edits

## Objective

British Columbia stopped changing its clocks in 2026 and now stays on UTC-7 all year. TimePool has no BC choice in its time zone pickers, so BC organizers have been using `America/Los_Angeles`, which still changes clocks and is now one hour off from BC every winter. This change gives organizers a BC time zone that is correct on every install, tells organizers with affected polls and booking pages that they may want to switch, and makes editing an existing poll safe: today any poll edit rebuilds every time slot, which drops the votes already collected. Booking pages can already be edited, time zone included, and keep that behaviour.

## Requirements

### BC time zone

1. **Picker entry.** Every organizer-facing time zone select (new and edit poll, new and edit booking page, install default in Settings) offers a BC choice backed by the IANA zone `America/Vancouver`, with a label that names BC and says the clocks do not change. It appears whether or not JavaScript runs.
2. **Correct on every install.** For any moment on or after March 8, 2026, `America/Vancouver` resolves to UTC-7 in every server-side conversion, including on hosts whose PHP time zone data predates the change. Moments before March 8, 2026 keep the historical rule (UTC-8 in winter, UTC-7 in summer). This covers poll slot storage and display, poll deadlines, booking slot generation, the organizer calendar, "today" for a booking page, exports (CSV, Word, Excel), emails, and `.ics`, Google, and Outlook calendar links.
3. **Correct for viewers.** A participant or invitee viewing times in the BC zone sees the correct time when their browser's own time zone data is out of date, both when the browser auto-detects `America/Vancouver` and when they pick BC in the display picker.
4. **One rule, one place.** The BC rule is defined once on the server and once in the browser script, and every conversion routes through it. Before hard-coding, the builder confirms the rule (effective date and offset) against the current IANA time zone database and records the release checked in a code comment.
5. **Hosts with current data.** On a host whose data already has the 2026 rule, results are identical to the host's own answer.
6. **No silent changes.** No stored poll, booking page, or setting changes its time zone on upgrade. `America/Los_Angeles` stays available and keeps changing clocks.

### Banner for affected organizers

7. **Who sees it.** A signed-in organizer sees a banner on the dashboard and the booking pages list when at least one of their polls or booking pages uses `America/Los_Angeles`. An admin also sees it when the install default is `America/Los_Angeles`.
8. **What it says.** BC no longer changes its clocks, TimePool now has a BC time zone, and items on Los Angeles time will be an hour off for BC in winter. It names each affected poll and booking page with a link to that item's Edit form. For an admin with an affected install default, it also links to Settings.
9. **Dismiss.** The organizer can dismiss the banner. The dismissal is saved on the server per organizer, survives sign-out, and works without JavaScript. The banner also stops showing once the organizer has no affected items.

### Safe poll edits

10. **Unchanged slots keep their votes.** When a poll is saved from the Edit form, every slot that is unchanged keeps its identity, its votes, and its place as the finalized time if it was one. A timed slot is unchanged when its real start moment and duration match a stored slot. An all-day slot is unchanged when its date matches.
11. **Changed slots.** A slot whose date, time, or duration was changed, or that was removed, loses its votes. New slots start with no votes. Reordering slots alone drops nothing.
12. **Confirm before dropping votes.** When a save would drop at least one vote or clear the finalized time, nothing is saved until the organizer confirms on a step that lists each affected slot and its vote count. Cancelling returns to the form with the typed changes intact. The step works without JavaScript. A save that drops nothing saves directly.
13. **Time zone change keeps the moment.** Changing a poll's time zone on the Edit form keeps every timed slot's real moment and the deadline's real moment. Only the clock labels change. This alone drops no votes and needs no confirmation. All-day slots keep their date.
14. **Form reflects the new zone.** After a time zone change is saved, the Edit form shows slot times and the deadline in the new zone. If the organizer changes the zone and also retimes slots in one save, the typed times are read in the new zone, and requirement 10 decides which slots count as unchanged.
15. **Other fields.** Title, description, location, hidden responses, show individual responses, and the deadline can be edited with no effect on votes.

### Booking pages

16. **No behaviour change beyond the BC entry.** Editing a booking page's time zone keeps today's behaviour: availability stays at the same clock times in the new zone, and existing bookings keep their real moment. The BC entry is selectable there.

### Tests

17. `php tests/run.php` gains coverage for: the BC offset after and before the effective date; the difference from Los Angeles in winter; booking slot generation in BC across the old November and March change dates; vote survival on an unchanged slot; vote loss only on changed or removed slots; finalized time survival; time zone change keeping slot moments and votes; and banner visibility and dismissal. The whole suite passes.

## Out of Scope

- A personal time zone setting on the organizer's profile.
- Switching any stored item to BC automatically or in bulk.
- Notifying participants by email when an edit drops their votes.
- Editing or rescheduling an individual booked appointment.
- A "keep the clock time, move the moment" option when changing a poll's time zone. To do that, the organizer retimes the slots.
- Other regions' time zone rule changes, and a general bundled time zone database.
- BC communities that follow Mountain time. They keep their existing IANA zones.
- A removal date for the banner. It goes away by dismissal or when no affected items remain.

## Constraints

- PHP 8.1+ target on shared hosting, SQLite through the existing PDO singleton, no new dependencies, and no build step.
- The local CLI that runs tests and lint is PHP 7.4 with 2019 time zone data. Use no PHP 8 syntax. Tests must pass on that data, which is the "old host" case.
- Follow the existing structure: function-based controllers, routes in `index.php`, model functions in `app/`, views in `app/views/`, and tests in `tests/run.php`.
- Files stay under 500 lines. `app/controllers/polls.php` is already over that, so new poll logic goes elsewhere or the file is split.
- Schema changes are additive only (`CREATE TABLE IF NOT EXISTS` or a new column). Existing data is not rewritten on upgrade.
- CSRF on every new POST, output escaped with `e()`, and links built with `url()` so subfolder and no-rewrite installs work.
- User-facing copy uses Canadian spelling.

## Edge Cases

- **Winter moment in BC:** January 15, 2027 at 9:00 AM BC time is 16:00 UTC. The same clock time in Los Angeles is 17:00 UTC.
- **Before the change:** January 15, 2026 at 9:00 AM BC time is 17:00 UTC. Past polls and bookings display as they did.
- **Old change dates:** A BC booking page generates slots across November 1, 2026 and March 14, 2027 with no gap, no repeated hour, and strictly increasing UTC starts.
- **Zone change with a seasonal difference:** A poll moved from Toronto to BC shows a 10:00 AM Toronto slot as 7:00 AM in July 2026 and 8:00 AM in January 2027. Votes stay in both cases.
- **Zone change crosses midnight:** A slot's date label changes in the new zone. The moment and votes stay.
- **Retimed slot matches another stored slot:** If an edit makes two rows describe the same moment and duration, one slot is kept with its votes, and no duplicate is created.
- **Duration change only:** Counts as a changed slot and goes through the confirmation step if it has votes.
- **Finalized slot removed or retimed:** The confirmation step says the finalized time will be cleared. On confirm, it is cleared.
- **All slots removed:** Refused with the existing "Add at least one time slot" message. Nothing is saved.
- **Closed or past-deadline poll:** Can still be edited under the same rules.
- **Two edits race:** The second save is checked against the stored slots at save time, so it cannot drop votes without its own confirmation.
- **Banner, organizer on US Pacific:** They dismiss it, and it does not return. Their items are untouched.
- **Banner, admin viewing another organizer's item:** The banner lists only the signed-in user's own items, plus the install default for admins.
- **Unknown zone submitted:** Still falls back to the install default, as today.

## Definition of Done

- [ ] On the local PHP 7.4 CLI with 2019 time zone data, a BC booking page with 9:00 AM availability lists a January 2027 slot stored as 16:00 UTC, and the organizer calendar and public page both show it as 9:00 AM.
- [ ] The same page switched to `America/Los_Angeles` stores that January slot as 17:00 UTC.
- [ ] The BC choice appears in the poll form, booking page form, and Settings with JavaScript off.
- [ ] A public booking page viewed in the BC zone shows 9:00 AM for that slot with JavaScript on, in a browser whose data still has the old rule.
- [ ] Editing only the title of a poll that has votes and a finalized time leaves every vote and the finalized time in place, with no confirmation step.
- [ ] Retiming one voted slot shows a confirmation naming that slot and its vote count. Confirming drops only those votes. Cancelling saves nothing.
- [ ] Changing a poll's time zone from Toronto to BC keeps every vote, keeps each slot's UTC start, and the Edit form shows the relabelled times.
- [ ] An organizer with a poll on Los Angeles time sees the banner listing that poll with a working Edit link. After dismissing it, the banner stays gone after signing out and back in. An organizer with no affected items never sees it.
- [ ] No stored time zone value changes when the upgrade runs.
- [ ] `php tests/run.php` passes, with the new tests from requirement 17 included.

## Open Questions

- The exact picker label wording for the BC entry. Working version: "Pacific Time, BC (no clock change)".

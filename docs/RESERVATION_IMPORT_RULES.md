# Reservation CSV import: rules and validation before build

**Current document.** It supersedes the other `CSV_*` and `RESERVATION_IMPORT_*` documents.
**Purpose:** tell on-site staff who is coming, when, and what price applies.
Imported reservations are **not used to validate availability**. External calendar sync stays the source for that.

## 1. Import rules

### Identity (no duplicates)
- Key: `source` (`booking` or `airbnb`) + `external_ref` (Booking "Book number", Airbnb "Confirmation code"), enforced by a unique database index.
- Known key: update the row. New key: create it. Same file twice: no changes.
- A reservation already typed in by hand (same property and dates, no key) is shown as "possible duplicate". The user chooses to skip it (default), link it (only if it has no payment attempts or receipts) or create a flagged one. "Mark as reviewed" clears the flag.
- A booking missing from a file is **not** cancelled, because exports are filtered by date range.

### Locked and editable fields
| Field | Rule |
|---|---|
| Property, dates, guest counts, price, status | **Locked.** Changed only in Booking.com or Airbnb, then re-imported. |
| Email, phone, internal notes | Editable. Email can be added later. Re-import never overwrites or erases them. |
| Guest name | Comes from the file. |

- Locks are enforced on the server, not only hidden on screen. Status change, delete, payment link, receipt and payment actions are blocked for imported reservations.
- Staff record presence with separate **Arrived** and **Departed** buttons (below), not by changing status. The completion job still marks the stay `completed` after check-out.
- File status: cancellation sets `cancelled`; active (`ok`, `Confirmed`, `Past guest`) sets `confirmed`, but never moves `completed` back. Unknown values hold the row for review.
- The newest upload wins, so an older export would roll data back. The preview must show every change before it is applied.

### Arrived and Departed
- New fields: `arrived_at`, `arrived_by`, `departed_at`, `departed_by`.
- Available to admins, concierges and assigned hosts. "Departed" requires "Arrived". Either can be undone.
- Not available on cancelled bookings. Re-imports never change these fields, and they do not change status.
- A cancellation received after "Arrived" is flagged "Needs review".

### Price
- Booking.com: store "Price" with its currency, labelled "Booking.com price". Never recalculate it.
- Airbnb: "Earnings" is **not imported**. Show "Price not provided", never zero.

### Flags
New fields: `external_ref`, `external_status`, `last_imported_at`, `locally_modified_at`, `locally_modified_by`, `needs_review_reason`.

| Badge | Meaning |
|---|---|
| Booking.com / Airbnb | Came from a CSV (`source`) |
| Modified locally | Staff added or changed email, phone or notes |
| Updated by import | The last file changed it |
| Needs review | Possible duplicate, or cancellation during a stay |

Only staff actions set "Modified locally", not the import or scheduled jobs.

### Availability
Imported reservations never block or free dates. They are excluded from:
- the availability check (`AvailabilityService`), used by booking, checkout and the mobile API;
- the date search filters in `routes/web.php` and `PublicPropertyController`;
- the `export.ics` calendar feed, which also prevents them echoing back to Booking.com or Airbnb.

All properties will have external calendar sync. The import preview still warns if a property's feed is missing or failing.

### Concierge and host view
- Add a source and flag filter, plus badges, to the existing `/admin/bookings` list, staff calendar and detail page. The staff calendar shows imported stays, labelled.
- Cleaning schedules include them (active imports are `confirmed`).
- Add an "Arrivals and departures" view: today, tomorrow, next 7 days.
- Access: existing `reservation-staff` middleware. Admins and concierges see their tenant; hosts see only their assigned establishments.

## 2. Existing code that must change first

| Risk | Cause | Required change |
|---|---|---|
| Guests without email get mixed together | `AdminReservationController::show` creates or reuses a customer user with a blank email, and lists other reservations by that email | Skip customer account, message thread and related bookings when email is empty |
| Imported guests without email cannot be saved | `reservation_guests.email` does not allow blank | Allow blank in the database. Regular forms keep requiring email. Save a later email on reservation and guest without creating a duplicate |
| Completion job cannot handle a blank email | `CompletePastReservations` queues to the reservation email; `email_outbox.recipient_email` is not nullable | See below |
| Full edit form would change locked data | `update` rewrites dates and recalculates price | Separate form for email, phone and notes |

### Completion email without a guest address
- Applies to any reservation with no email, imported or not.
- Send to the hosts assigned to the establishment and the tenant's concierges, so the host can follow up. Include guest name, phone, property, dates and booking reference.
- If neither exists, send to the tenant admins.
- If there is a guest email, the guest receives it as today.
- One failed email must not stop the job for other reservations.

Database changes ship as a Laravel migration (`php artisan migrate`). The SQL dumps in `database/` are not updated.

## 3. What the sample files show

- **Booking.com:** UTF-8 with BOM, ISO dates, price like `87.38 EUR`, statuses `ok` and `cancelled_by_guest`, property in "Unit type".
- **Booking.com phone `2.34706E+12`:** the number was damaged, typically by saving in Excel. Upload the original download and reject such values.
- **Airbnb:** phone in "Contact", statuses `Confirmed` and `Past guest`, property in "Listing", "Earnings" (ignored).
- The Airbnb sample looks illustrative. Validate with a real export, including a cancelled booking.
- Map each "Unit type" / "Listing" name to a property once. Unmapped rows are held. One file can cover many properties.

**Privacy:** `docs/sample-data/` holds guest names and phone numbers and is not git-ignored. Do not commit real data; anonymize it. The application does not keep the uploaded file; parsed rows are cached for one hour between preview and apply.

## 4. Validation checklist (complete before live use)

### Decisions
- [x] Booking data is locked; email, phone and notes are editable.
- [x] Imports are ignored for availability and shown on the staff calendar.
- [ ] Concierges see all properties in the tenant (assumed).
- [ ] Imports are left out of platform revenue and occupancy reports (assumed).
- [x] Separate Arrived and Departed markers.
- [x] Airbnb earnings are ignored.
- [x] Email stays required on regular forms; imports may be blank.
- [x] All properties have calendar sync.
- [ ] Booking.com "Price" does not show whether the guest already paid. Label it "Booking.com price", never "amount due".

### Data
- [ ] Real, unedited export from each platform, including a changed and a cancelled booking.
- [ ] Full list of status values from each platform.
- [ ] Property name mapping for every listing and unit.
- [ ] How a multi-room booking appears (held for manual review until confirmed).

### Acceptance tests
| # | Action | Expected |
|---|---|---|
| 1 | Import the same file twice | Second run: 0 created, 0 changed |
| 2 | Change status in file and re-import | Same reservation updated, "Updated by import" |
| 3 | Add email, phone and note, re-import | All kept, "Modified locally" |
| 4 | Try to change dates, price or status, including by direct request | Refused |
| 5 | Change price in file and re-import | Price replaced |
| 6 | Import a cancellation | Cancelled, cleaning visit reviewed |
| 7 | Import two bookings without email | No shared customer, no import emails |
| 8 | Complete a stay without email | Host and concierge emailed once |
| 9 | Import a stay on free dates | Availability and `export.ics` unchanged |
| 10 | Unmapped listing or unknown status | Row held, others imported |
| 11 | Log in as host, concierge, another tenant | Each sees only what is allowed |
| 12 | Mark Arrived and Departed, then re-import | Markers and who set them are kept |
| 13 | Import an Airbnb booking | No amount stored from "Earnings"; "Price not provided" |
| 14 | Submit a regular form without email | Refused as today |

## 5. Build order (after sign-off)
1. Fix the risks in section 2.
2. Migration and unique index.
3. Parser, preview (dry run) and apply, with an import log.
4. Badges, filters, arrivals/departures view and Arrived/Departed buttons.
5. Run the acceptance tests on staging with a database backup.
6. Automation: the agent submits files to the same preview/apply service, and pauses when rows need review.

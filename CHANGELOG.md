# Changelog

## [3.6.2]
### Changed
* `vendor/` is no longer part of the repository; the dependencies (mPDF incl. FPDI, Twig, psr/log) are installed with Composer from `composer.lock`
### Upgrade
* Run `composer install --no-dev` in the plugin directory before updating the plugin; without this step no certificate can be printed (error message, cause in the ILIAS log)
### Fixed
* If the Composer dependencies are missing, printing a certificate shows an error message (with a hint for administrators) and writes the cause to the ILIAS log instead of a fatal error; resetting the configuration no longer needs them; an incomplete installation without mPDF is treated the same way
* Results tab, single and multiple result view: the limit mark of each objective shows its current pass limit like the tracking tool (60 % without qualifying test); the colour still follows the limit stored with the result
### Added
* `TrackingTool::getRequiredPercentageRange()`: lowest and highest current pass limit of the objectives of a course, used by the tracking tool for its intro text

## [3.6.1]
### Fixed
* Certificate: the row for not suggested learning modules is no longer printed if their total is 0 (self print and bulk print)
* Learning objective results: after the pass limit of a qualifying test has changed, objectives are no longer listed twice; each result is judged by the limit stored with it, results tab and certificate counts are corrected accordingly
* Tracking tool data: each row carries the current pass limit of its objective's qualifying test for display (`ilLOUtils::lookupObjectiveRequiredPercentage()`) and its passed status, judged by the limit stored with the result
* A result without points (e.g. a test only started) never counts as passed, also with a limit of 0 %; this affects the tracking tool, the results tab and the certificate counts

## [3.6.0]
### Upgrade
* After the update, rebuild the artifacts (`php cli/setup.php build`); otherwise the CSRF token of the results tab actions is not checked
### Added
* Results tab: new row action "Send learning recommendation" sends existing recommendations whose mail has not been sent yet (e.g. no sender was configured when they were generated); it is disabled in rows without recommendations or with a mail already sent
* Only recommendations with an active calculation are sent (as in the LOS plugin); nothing is sent if the calculation is deactivated for the course
* After sending, success is checked on the notification; if it cannot be confirmed, an error asks to check the sender, the mail settings and the log before sending again
* Parallel requests for the same user and course (double click, two tabs) send only once; the second one gets the message that sending is already in progress
### Security
* Results tab: all row and bulk actions (incl. "Generate learning recommendation" and "Send learning recommendation") require the ilCtrl CSRF token; requests without a valid token show the results table with a message that the link has expired

## [3.5.0]
### Upgrade
* Before updating, add the keyword `Teilnahmebescheinigung-Sitzungen` to the session groups in their tab "Metadata" (Keywords); otherwise their sessions and IASS are no longer counted
### Changed
* The session group is recognised by a LOM keyword instead of being the first group next to the course: groups next to the object with the tab whose keywords contain `Teilnahmebescheinigung-Sitzungen` (case-insensitive); several such groups all count
* The keyword can be changed in the plugin configuration; an empty keyword means there is no session group
* Result table and certificate read IASS and sessions from the same objects: the object with the tab and all session groups; without a session group only the object itself counts
* The results tab warns if more than one group carries the keyword (e.g. a copied group) and names these groups; all of them are still counted
### Removed
* Fallback to the first group next to the parent object
### Fixed
* An IASS linked into several counted containers is counted once per user

## [3.4.1]
### Fixed
* Results tab no longer fails with a TypeError if no group lies next to the course; sessions are then taken from the course

## [3.4.0]
### Changed
* Combined release: contains AN17 (3.2.0, 3.2.1) and AN18 (3.3.0)

## [3.3.0]
### Fixed
* TrackingTool counts a course as completed when its required percentage is reached (previously fixed 60 %)

## [3.2.1]
### Changed
* Printing several or all certificates: the success message shows how many certificates were created and how many users were skipped because their first or last name is missing
* Users without first or last name are filtered only once before printing; an empty user list no longer falls back to all group members
### Fixed
* Wrong language keys for "Results for", the eMentoring print buttons and "No users selected"
* Hard-coded texts replaced by language variables: hidden column title, Excel sheet name, file removal messages, title of new templates, placeholder descriptions in the certificate text forms
* The section title of the "Period & Calculation Type" form now matches its tab title
* Certificate configuration forms: fields are labelled with readable texts instead of the raw config keys (unknown keys still show the key)
* Language texts: label of the issuer signature field (was the key itself), German "Schlüsselwort" and "Keine Benutzer ausgewählt"
* Certificate PDF: "Yes"/"No" and the result sentences come from the language files; the PDF texts (incl. labels and salutation) are always German, independent of the user language

## [3.2.0]
### Changed
* Result table: "Processing of Cross-Disciplinary Homework (Passed/Total)" is colored again with the rules of the former progress bars (green/orange/red/grey, based on the configured period), now as a colored badge around the value
* Result table: "Processing of Recommended Mathematics Learning Modules" is now colored with the same rules as well (previously only the fallback without results was a progress bar)
* While the period is running, the badge tooltip shows the target value; the Excel/CSV export stays plain text
* Faster certificate printing: tracking tool data is loaded once per course instead of per user
* Result table shows exercise progress as passed/total instead of progress bars (faster)
### Fixed
* Printing several certificates without a selection shows "No Users Selected" instead of "-no_records_selected-"
* Exercise results are summed over all exercises of the group instead of using only the last one (table, certificate and the prefilled "homework" value when editing a certificate)
* Self print (tracking tool) no longer fails with HTTP 500 when the user has no certificate user data; the name falls back to the entered or an empty name
* No blank page between page 1 and page 2 of a certificate when page 1 is completely filled
* Location/date and the signature block are no longer split across pages; if they do not fit on page 1 they move to the next page together
### Removed
* Result table column "Bearbeitung der Aufgaben zu überfachlichen Themen (Anzahl)" (duplicated the passed count of the passed/total column)

## [3.1.0]
### Added
* New columns "Generated at" (date and time the learning suggestions were generated), "Learning objective suggestions" and "Notification sent" in the results table
* New row action "Generate learning recommendation" in the results table: starts the calculation of the learning suggestions (LearningObjectiveSuggestions plugin) for an active participant of the course's initial test and sends them to the user, if no suggestions exist yet

### Fixed
* Excel/CSV export: header and values are built from the same column list, so every value is under the right title (the header no longer contains an "invisible" column, missing values no longer shift the following columns)
* Excel/CSV export: cells contain plain text only (no HTML or progress bar markup, line breaks kept)

### Security
* The regenerate action only accepts course/group members and requires a selected row

## [3.0.1]
### Removed
* UDF field "UDF Editor Object for Name Entry" (`true_name_helper`), including its config entry

## [3.0.0]
### Updated
* Plugin for release_11 updated

### Added
* Pagination and sorting in the results table (25 rows per page by default). Only the users on the current page are calculated, so large courses load faster
* Confirmation dialog (modal) before resetting the configuration
* Error message and redirect back to the course/group when the user has no permission (previously: redirect to the login page)

### Changed
* Results tables (overview, single result, multiple results) rebuilt with with the ILIAS UI framework (data tables, filters, forms)
* The plugin (tab, results, print) is only available for courses/groups  whose title contains a configured keyword. Empty keywords no longer match every title
* Initial test results are limited to the current course
* Self-printing of certificates is only possible for members of the course/group within the configured time window

### Removed
* Attendance list (xali) integration
* Unused code

### Security
* CSRF protection for all commands that change data (ilCtrlSecurityInter, token checks)
* Commands restricted to fixed allow-lists in all GUIs
* Checks that users belong to the course/group for all user IDs taken  from the request
* Output escaped against XSS; CSV/Excel export protected against formula injection

## [2.1.0]
### Removed
* Option to print certificates in courses for users
### Added
* Display individual assessments in certificate
* Display sessions in certificate
### Changed
* Font of certificate

## [1.2.0]
* Update for ilias9

## [1.1.0]
* fixes in permission handling

## [0.1.5]
* Only show e-mentorings of specific group
* Only show exercises of specific group
* Count Attendance List

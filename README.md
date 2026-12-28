# Blind Verification Entry

**A REDCap external module for real-time, blind double data entry inside a single record.**

Data is entered once on a **first entry form**. A second person re-enters it on a **verification form**. As each value is entered, the module checks it against the first entry. Typos are caught while the source document is still in hand. The verifier never sees the first entry unless a value still doesn't match after a blind re-check.

Version 1.2

---

<a id="contents"></a>

## Contents

1. [How it works](#how-it-works)
2. [Key terms](#key-terms)
3. [Installation (REDCap administrators)](#installation-redcap-administrators)
4. [Setting up a project (builders)](#setting-up-a-project-builders)
5. [Workflows](#workflows)
6. [Using the module (enterers, verifiers, reviewers)](#using-the-module)
7. [The Entry Verification page](#the-entry-verification-page)
8. [Testing your project setup before going live](#testing-your-project-setup-before-going-live)
9. [Things to look out for](#things-to-look-out-for)
10. [Data, logging and privacy](#data-logging-and-privacy)
11. [Reference](#reference)
12. [FAQ](#faq)
13. [Changelog](#changelog)

---

<a id="how-it-works"></a>

## 1. How it works

```
 Paper / source document
          │
          ▼
 ┌──────────────────────┐        ┌──────────────────────────┐
 │  First entry form    │        │  Verification form       │
 │  (entered by person A)│◄──────│  (entered by person B)    │
 └──────────────────────┘ checks │  fields tagged            │
                          each   │  @VERIFY-ENTRY="field"   │
                          value  └──────────────────────────┘
```

For each field on the verification form:

1. **Match.** A green **✓ Matches first entry** badge appears. Nothing else happens.
2. **First mismatch (blind re-check).** A pop-up says the value doesn't match and asks the verifier to look at the source document again. The field is cleared so the value must be re-typed. **No values are shown.**
3. **Still doesn't match.** What happens next depends on the project setting:
   - **Verifier settles it (default).** A pop-up shows both values. The verifier picks the correct one (or enters a new one) and gives a reason. If the first entry was wrong, the module corrects it.
   - **Reviewer settles it.** The field is flagged, and a reviewer settles it later on the Entry Verification page.
4. **On save:** every field is checked again. Any field that still doesn't match is listed, and the verifier can go back to the form or save anyway.
5. **Verified:** if every checked field matches when the form is saved, the module sets the form to **Complete**. A green **Form verified** banner, with the date, time and verifier, shows the next time the form is opened. A form saved with mismatches can't stay Complete: it's set back to Incomplete. So **Complete always means verified**.

Once a verification form has been saved, its first entry form is **locked** so it can't drift away from what was verified. A reviewer can unlock it to make corrections. If the first entry changes after verification, the verification form is automatically set back to **Incomplete**.

Comparisons always happen on the REDCap server. First entry values are never sent to the verifier's browser unless the module deliberately reveals them in step 3.

[↑ Back to contents](#contents)

---

<a id="key-terms"></a>

## 2. Key terms

| Term | Meaning |
|---|---|
| **First entry form** | The original form (person A's entry). Also called form 1 or the source form. |
| **Verification form** | The second form, whose fields are tagged with `@VERIFY-ENTRY`. Also called form 2. |
| **Enterer** | Person who completes the first entry form. |
| **Verifier** | Person who completes the verification form. Should be a different person from the enterer. |
| **Reviewer** | Person who settles flagged mismatches, unlocks forms and reads the audit trail. Users with Project Design rights are always reviewers; others can be added in the settings. |
| **Blind re-check** | The first mismatch prompt, which asks for re-entry without revealing any values. |
| **Settling** | Deciding which value is correct after the blind re-check fails. |
| **Lock** | The module's own read-only state for a first entry form. It's separate from REDCap's Record Locking feature. |
| **Reset** | Setting a verification form back to Incomplete because its first entry changed. |

[↑ Back to contents](#contents)

---

<a id="installation-redcap-administrators"></a>

## 3. Installation (REDCap administrators)

1. **Copy the folder.** Put the `blind_verification_entry_vX.Y` folder (for example `blind_verification_entry_v1.2`) into REDCap's `modules/` directory. The folder name must keep its version suffix.
2. **Enable it system-wide.** Go to **Control Center → External Modules → Manage**.
3. **Enable it on a project.** Do this on the project's **External Modules** page, or let project designers do it if your settings allow.
4. **Upgrading.** Copy the new version's folder next to the old one, then choose the new version in Control Center. Settings and the verification log carry over.

**Requirements**
- REDCap 15.0.10 or later. Tested on REDCap 15.0.10 with PHP 8.1.13 and MySQL 8.0.31.
- PHP 8.1 or later.
- External Module framework version 14, which these REDCap versions include.

**Settings only an administrator can change**
- *Allow the person who entered the first form to verify it.* See [Workflow D](#workflow-d).

[↑ Back to contents](#contents)

---

<a id="setting-up-a-project-builders"></a>

## 4. Setting up a project (builders)

### 4.1 Create the verification form

**Option A: Build Verification Form page (recommended).** Needs Project Design rights.

1. **Open the page.** Go to **External Modules → Build Verification Form** in the left menu.
2. **Fill in the three settings:**
   - the first entry form to copy
   - a field-name suffix (default `_v2`)
   - a name for the new form (default `<form>_verify`)
3. **Download the dictionary.** Click **Download data dictionary**. You get your **whole** data dictionary with the new form added at the end.
4. **Upload it.** Go to **Project Setup → Data Dictionary** and upload the file. If the project is in production, do this in Draft Mode.

The copy is adjusted in several ways:
- **Renamed and tagged:** every field gets the suffix and `@VERIFY-ENTRY="original_field"`.
- **Left out:** calculated fields, `@CALCTEXT`, `@CALCDATE`, file upload and signature fields, and the record ID field.
- **Copied without a tag:** descriptive text, so the layout matches the paper form.
- **Branching logic:** rewritten to use the new field names.
- **Matrix group names:** given the suffix.
- **Other action tags:** removed, so nothing pre-fills or displays first entry values. Add back any you need, such as `@HIDDEN`, but see [section 9](#things-to-look-out-for).

**Option B: Tag fields by hand.**

Add this to the **Action Tags / Field Annotation** of each verification field:

```
@VERIFY-ENTRY="first_entry_field_name"
```

Rules for a valid tag:
- **Other form:** the field it points to must exist and be on a **different** form.
- **Same field type,** with the **same choice codes** for radio, dropdown and checkbox fields. Labels can differ.
- **Dates:** both fields must be the same kind (date, datetime, or datetime with seconds). The display format can differ, so an M-D-Y field can verify a Y-M-D field.
- **Not allowed:** a calculated, file or descriptive field on either side.

Tags that break these rules are ignored and listed under **Setup** on the Entry Verification page.

### 4.2 Verify only some fields (optional)

You don't have to verify every field. Tag only the fields that matter, such as primary outcomes, eligibility and dates. Untagged fields on the verification form are ignored. See [Workflow C](#workflow-c).

### 4.3 Longitudinal projects and repeating forms

- **Events:** assign the verification form to the **same events** as its first entry form. Values are compared within the same event only.
- **Repeating:** if both forms are repeating, instance *n* is compared with instance *n*.
- **Mixed:** if the first entry form doesn't repeat but the verification form does, every instance is compared with the single first entry.
- **Multiple first entry forms:** one verification form can check fields from several first entry forms in the same event.
- **Chains aren't supported:** a form can't be both a first entry form and a verification form. The Setup section warns about this.

### 4.4 User rights (this is what makes it blind)

| Role | First entry form | Verification form | Other rights |
|---|---|---|---|
| Enterer | View & Edit | **No Access** | – |
| Verifier | **No Access** | View & Edit | – |
| Reviewer | View & Edit (or Read Only) | View & Edit | Listed as a reviewer, or has Project Design |
| Everyone except reviewers and admins | – | – | **No Delete Records** (and no per-form delete, if your REDCap has it) |

The Entry Verification page lists every user who can see a first entry form **and** edit its verification form. If verifiers can open the first entry form, the entry isn't blind.

**Data Access Groups:** verifiers and reviewers can only check and settle records in their own group.

### 4.5 Module settings

Set these on the project's **External Modules** page, under **Configure**.

| Setting | Default | What it does |
|---|---|---|
| Who settles a mismatch that persists after the blind re-check | The verifier | **Verifier:** a pop-up shows both values and the verifier chooses. **Reviewer:** the field is flagged, the verifier's value is kept, and a reviewer settles it on the Entry Verification page. |
| Blind re-checks before the first entry value is shown | 1 | How many blind re-checks happen before values are revealed (or flagged). |
| Don't change the form status automatically | Off | When off, a verification form is set to Complete when every checked field matches, and back to Incomplete if it's saved as Complete with mismatches. When on, the module still records verification and shows the banner, but leaves the status as the verifier set it. |
| Also set the first entry form to Complete when verified | Off | When on, a fully verified save of the verification form also sets its first entry form(s) to **Complete**. Survey first entry forms are never changed. If the first entry is later corrected, its status is whatever the person who saved it chose. |
| Make the reason for settling a mismatch optional | Off (reason required) | When on, the reason box can be left empty. |
| Text comparisons are case-sensitive | Off | When off, `ann lee` matches `Ann Lee`. Extra spaces are always ignored. |
| Allow the person who entered the first form to verify it | Off (**admins only**) | Lets one person do both entries. |
| Verification reviewers | none | Extra users who can see the Entry Verification page and settle, unlock and export. Users with Project Design rights are always reviewers. |

### 4.6 Calculated fields

Calculated fields are never re-entered. If every input to a calculation is verified, the result is verified too. The Setup section warns when a calculation on a first entry form uses an input that **isn't** verified. Either verify that input too, or accept that the result isn't fully verified.

If staff copy a hand-calculated total from paper, you can add an ordinary number field for that total to the first entry form and verify it like any other field.

[↑ Back to contents](#contents)

---

<a id="workflows"></a>

## 5. Workflows

### A. Paper forms with two different staff (standard)

The classic setup. Paper forms are entered by one person and verified by another.

1. **Set up** as in section 4: verifiers have *No Access* to the first entry form, and resolution is set to **Verifier**.
2. **Enterer:** enters the paper form on the first entry form.
3. **Verifier:** opens the verification form for the same record and enters from the **same paper form**. Mismatches are re-checked and settled on the spot.
4. **Lock:** saving the verification form locks the first entry form.
5. **Reviewer:** checks **Open mismatches** now and then. This should be empty unless someone used *Save anyway*.

*Good for:* most studies. Errors are fixed while the paper is still in hand.

### B. Reviewer settles disputes (stricter studies)

The verifier never chooses between values. A third person does.

1. **Set resolution** to **Reviewer**, and list your reviewers.
2. **Verifier:** after the blind re-check fails, the field is **flagged**. The verifier's value is kept and they carry on.
3. **Reviewer:** on the Entry Verification page, clicks **Review** on each flagged row, checks the source, chooses the correct value and gives a reason. Both forms are updated.

*Good for:* regulated or audited studies, or when verifiers are less experienced.

<a id="workflow-c"></a>

### C. Verify critical fields only

1. **Build the form** with the builder, or by hand.
2. **Tag selectively:** keep `@VERIFY-ENTRY` only on critical fields, and delete or skip the rest.
3. **Run** Workflow A or B as usual.

*Good for:* long forms where full double entry costs too much. A common pattern is to always verify primary outcome, eligibility and key date fields.

<a id="workflow-d"></a>

### D. One person does both entries (small teams, pilots, training)

1. **Ask an administrator** to turn on *Allow the person who entered the first form to verify it*.
2. **Give the person access to both forms.** The blinding warning will list them, which is expected.
3. **Leave a gap.** Ideally do the second entry a few days later, so values from the first entry aren't remembered.

*Trade-off:* this still catches typos, but it's weaker than independent entry. The audit trail shows the same person did both.

### E. Longitudinal studies and repeating visits

1. **Assign** each verification form to the same events as its first entry form.
2. **Repeating forms:** make the verification form repeat the same way. Verify each instance separately (for example, Visit 2 against Visit 2).

The Entry Verification page shows events and instances for every row.

### F. First entry collected as a survey

**When to use it:** participants fill in a paper version of a survey, staff type it in through the survey, and then verify it.

1. **Set up** the first entry form as a survey. Collect it on paper or online as usual.
2. **Verify:** staff enter from the source on the verification form using the **data entry page**.
3. **Survey options:** turn off *Save & Return Later* and *editing of completed responses*, unless you want participants to be able to change answers after verification. If they do change an answer, the verification form is reset and the change shows as "via survey".

**When not to use it:** if participants type their own answers online, there's nothing transcribed to verify.

### G. Corrections after verification

1. **Unlock:** a reviewer clicks **Unlock** for the form under **Locked first entry forms**.
2. **Correct:** someone edits and saves the first entry form.
3. **Automatic reset:** the verification form is set back to **Incomplete**. Its banner lists the fields that no longer match. The reset shows in the report.
4. **Re-verify:** the verifier opens the verification form and moves through the listed fields. They're re-checked even if the value isn't changed. Then the verifier marks the form complete again.
5. **Relock:** saving the verification form locks the first entry form again.

### H. Moving from Development to Production

1. **Test** your setup in Development (section 8).
2. **Delete test records** as usual for your institution.
3. **Clear the history:** on the Entry Verification page, click **Clear verification history**. REDCap's own *delete all records* step doesn't clear the module's log.
4. **Move to Production.**

### Not a good fit: asking participants to confirm their own details

Asking participants to review contact information you have on file is better done with a separate survey that pipes in the current values, plus a staff review step. This module hides values from the person re-entering them, which is the opposite of that.

[↑ Back to contents](#contents)

---

<a id="using-the-module"></a>

## 6. Using the module

### 6.1 Enterers (first entry)

Enter the form as usual. The first entry form is locked once its verification form has been saved. When it's locked:
- **A banner says:** *"This form is locked because verification entry has started."*
- **Fields are read-only,** and the Save and Delete buttons are hidden.
- **To correct something,** ask a reviewer to unlock it.

### 6.2 Verifiers (second entry)

**Before you start:** have the **same source document** the first entry was made from. Enter exactly what's on the source. Don't assume the first entry is right.

**On the form**
- **Banner:** a blue banner at the top says the form is checked against the first entry.
- **When values are checked:** each value is checked when you **leave** the field (Tab, or click elsewhere). Checkboxes are checked when you leave the whole question.
- **Badges** next to each field:

| Badge | Meaning |
|---|---|
| ✓ Matches first entry | Matches. |
| Re-check needed | Didn't match and needs re-entering, or no longer matches after the first entry changed. |
| Flagged for reviewer | Didn't match after re-check, and a reviewer will settle it (reviewer mode). |
| No first entry to check against | The first entry form hasn't been entered, or was deleted. |
| Could not check | Something went wrong (for example, the session timed out). Try again, or tell a reviewer. |

**If a value doesn't match**
1. **First time:** a pop-up asks you to re-check the source. The field is cleared. Re-enter the value from the source, not from memory.
2. **Still doesn't match, verifier mode:**
   - **A pop-up shows both values.** Look at the source again.
   - **Choose one option:**
     - *The first entry is correct*
     - *My entry is correct* (the first entry form is corrected for you)
     - *Neither is correct*, then enter the correct value
   - **Give a reason** (for example, "Checked CRF page 2: first entry typo"). Your form field updates automatically.
3. **Still doesn't match, reviewer mode:** the field is flagged and your value is kept. Carry on with the form.

**Invalid values:** if REDCap rejects a value (for example, 2/30/2025), fix it using REDCap's own message. Invalid values aren't counted as mismatches.

**Saving**
- **Everything matches:** the form saves normally.
- **Otherwise:** a pop-up lists fields that **don't match** and fields **not entered yet** (blank where the first entry has a value).
  - **Return to the form:** closes the pop-up, marks those fields, and jumps to the first one. Each field is checked when you enter or leave it.
  - **Save anyway:** saves the form. Those fields show as open mismatches for a reviewer. If you'd marked the form Complete, it's saved as **Incomplete** instead; the pop-up tells you so.

**Blank fields** are never checked while you work. They show *Not entered yet* only in the save warning, and don't count as mismatch attempts.

**When the form is verified**
- If every checked field matches when you save, the form is set to **Complete** automatically (unless your project turned that off).
- Next time it's opened, a green banner reads: *"✓ Form verified on <date and time> by <user>. All N checked fields match the first entry."*

**Other banners you may see**
- *"You entered the first entry form for this record…"* means someone else has to verify this record.
- *"The first entry … hasn't been entered, or was deleted"* means you can type, but nothing can be checked yet.
- *"The first entry form was changed … so this form was set back to Incomplete"* means you should re-check the listed fields and mark the form complete again.

### 6.3 Reviewers

You can see **External Modules → Entry Verification** in the left menu. From there you can:
- settle flagged mismatches and mismatches someone saved without settling (**Review**)
- unlock first entry forms for corrections (**Unlock**)
- filter and download the audit trail of settled mismatches (**Download CSV**)
- see who changed what and why
- clear the verification history (Project Design rights in Development; administrators only once in Production)

Section 7 describes each part of the page.

[↑ Back to contents](#contents)

---

<a id="the-entry-verification-page"></a>

## 7. The Entry Verification page

Visible to users with Project Design rights and listed reviewers. Sections from top to bottom:

| Section | What it shows | Actions |
|---|---|---|
| **Setup** | Each verification form, the forms it checks against, and the number of fields. Below that: setup problems (bad tags, different types or choices, unverified calculation inputs, survey warnings) and the **blinding check** (users who can see both forms). | – |
| **Open mismatches** | Every saved verification form value that differs from its first entry: flagged fields, values saved with *Save anyway*, and fields that changed after a reset. If the first entry form is empty, there's one **No first entry** row instead of one row per field. | **Review**: shows both values; choose and give a reason, and both forms are updated. The record link opens the verification form. |
| **Settled mismatches** | The audit trail: when, record, event, instance, field, outcome, whether form 1 was changed, who settled it (verifier or reviewer), and the reason. Newest first. | Filter by text, outcome, or *form 1 changed*. **Download CSV** exports what's shown. |
| **Verification forms reset** | Each time a verification form was set back to Incomplete: when, which forms, status before, and who changed the first entry (or "via survey"). | – |
| **Deleted forms** | First entry and verification forms that were deleted. Deletions made with *Delete data for this form* show who did it. Others (whole record deleted, API, import) show when they were noticed, with the user unknown. | – |
| **Locked first entry forms** | First entry forms currently locked, with when and by whom. | **Unlock** |
| **Activity by field / by verifier** | Counts of mismatches, mismatches fixed on re-check, which entry was right, and flags. | – |
| **Verification history** | Every time the history was cleared. | **Clear verification history** |

**Reading the activity counts**
- **Many "Fixed on re-check" for one verifier** usually means typing slips by that verifier.
- **Many "First entry was right"** means the verifier's entries were wrong.
- **Many "Second entry was right"** means the first entries were wrong. Check the enterer's training.
- **One field with many mismatches** may mean the field, or the paper form, is confusing.

[↑ Back to contents](#contents)

---

<a id="testing-your-project-setup-before-going-live"></a>

## 8. Testing your project setup before going live

Test in **Development** with test records and at least three test accounts: an enterer, a verifier and a reviewer.

**Setup checks**
- [ ] The Entry Verification page lists every verification form with the expected number of fields.
- [ ] No unexpected setup problems. You expect warnings only for things you chose on purpose, such as unverified calculation inputs.
- [ ] The blinding check lists nobody, or only people you expect, such as reviewers.
- [ ] Longitudinal projects: verification forms are assigned to the same events. Repeating forms repeat in the same way.

**Walk-through with test records**

| Do this | Expect |
|---|---|
| As the **verifier**, try to open the first entry form | No access |
| As the **enterer**, try to open the verification form | No access (or the same-person block, if the enterer has access) |
| Verify a record with every value matching | ✓ badge on each field, saves without warnings, first entry form now locked |
| Enter one wrong value | Blind re-check pop-up, field cleared |
| Enter the same wrong value again | Both values shown (or flagged, in reviewer mode) |
| Settle it with *My entry is correct* | First entry form updated, and a row in **Settled mismatches** |
| Enter a date typed as `2/3/2024` (matching) | Matches. The date format is handled. |
| Type `70.5` where the first entry is `70.50` | Matches |
| Test each kind of field you use: checkbox, autocomplete dropdown, slider, radio grid | Each one gets checked and a badge |
| Leave a field blank and save | Pop-up lists it under *Not entered yet*. *Return to the form* goes back to it; *Save anyway* puts it in **Open mismatches** |
| As the **enterer**, open the locked first entry form | Read-only with a banner |
| As a **reviewer**, unlock it, then edit and save it as the enterer | Verification form set to Incomplete, and a **reset** row on the report |
| Open the verification form again | Banner listing the field that changed |
| Settle a mismatch from the **Review** button | Both forms updated |
| Delete a test verification form | First entry form no longer locked |
| If form 1 is a survey: change an answer through the survey after verification | Reset shown as "via survey" |
| Download the **Settled mismatches** CSV | Opens correctly in Excel |

**When you're done**
1. Delete the test records.
2. Click **Clear verification history**.
3. Move to Production.

[↑ Back to contents](#contents)

---

<a id="things-to-look-out-for"></a>

## 9. Things to look out for

**Blinding**
- **No access to form 1:** verifiers must have **No Access** to the first entry form. Read Only is enough to break blinding.
- **Action tags that show values:** on the verification form, don't use `@DEFAULT`, `@SETVALUE`, piping (`[field]`) or `@CALCTEXT` that refer to first entry fields. They can show the first entry values.
- **Shared branching:** branching logic on the verification form should use **verification** fields. The builder rewrites this for you. If branching uses a first entry field, a question appearing or not appearing tells the verifier something about the first entry.
- **Reports and exports:** reports, the Record Status Dashboard and data exports can show first entry values to anyone allowed to see them. Check report access and export rights for verifiers.

**Changing the design mid-study**
- **Renaming fields:** if you rename a first entry field, update the matching `@VERIFY-ENTRY` tags, or verification stops for that field. It will show under Setup.
- **Changing choice codes:** change them on **both** forms. Fields whose codes differ are ignored and show under Setup.
- **New fields:** add the matching verification field and tag. The builder only copies forms; it doesn't keep them in sync.

**Routes the lock doesn't cover**
- **API and Data Import Tool:** data imported this way skips the lock and the live checks. Any mismatches still show on the Entry Verification page.
- **Surveys:** a respondent returning to a first entry survey can change answers. The module resets verification, but it can't prevent the change. Turn off survey return and edit options if that matters.
- **REDCap's own record locking:** if you also use REDCap's Record Locking or E-signatures on first entry forms, the module may be unable to correct a locked form when *My entry is correct* is chosen. You'll get an error message, and nothing is changed.

**People and permissions**
- **Same-person rule:** it only knows about first entries saved **after** the module was enabled on the project.
- **Delete rights:** limit them. Deleting releases locks and starts the history fresh for that form. That's by design, but it removes the protection the lock provides.
- **Timeouts:** if a verifier's session times out halfway through, a check may fail with *Could not check*. Log in again and re-check the field.

**Deleting forms after verification**

> ⚠️ **Avoid deleting first entry or verification forms once verification has started.** Deleting is rarely needed (unlock and correct instead), and the module's logging of deletions has real limits.

- **REDCap doesn't tell modules when data is deleted.** The module can't stop a deletion, and it can't save a copy of what was deleted.
- **What the module can record:**
  - *Delete data for this form* on the data entry page is logged with who did it and when.
  - Anything else (deleting the whole record, the Record Home page, the API, a data import) is only noticed the next time someone opens the form and finds it empty. The **Deleted forms** table then shows when it was noticed, not when it happened, and the user as unknown.
- **What happens after a deletion:** the lock is released, mismatch counts and "who entered it" start fresh, and the form must be entered and verified again. Settled mismatches and resets from before the deletion stay in the audit trail.
- **REDCap's own Logging page** is the authoritative record of every deletion, including who deleted what and the values that were removed. Use it for audits.
- **Prevent it:** give the *Delete Records* right (and per-form delete rights, if your REDCap version has them) only to reviewers or administrators. A locked first entry form can't be deleted from the data entry page, but a verification form can.

**Changing first entry status automatically (optional setting)**
- **Alerts and survey invitations:** if your project triggers Alerts & Notifications or Automated Survey Invitations when the first entry form becomes Complete, check whether a status set by the module triggers them before turning this on.
- **Surveys:** survey first entry forms are skipped, because their status shows whether the respondent finished.

**Audit and privacy**
- **Reasons are free text,** and staff may type identifying details into them. Everyone who can see the Entry Verification page can read them, including in the CSV.
- **The audit trail lives in the module's log.** Clearing the history deletes it permanently. Download the CSV first if you need a copy.

**Performance**
- **Large projects:** the Entry Verification page compares all records whenever it's opened. Very large projects may load slowly.

[↑ Back to contents](#contents)

---

<a id="data-logging-and-privacy"></a>

## 10. Data, logging and privacy

**Where things are stored**

| What | Where |
|---|---|
| Project data (both forms) | The project's data, as usual. |
| Corrections the module makes | Saved through REDCap's standard data-saving function, so they appear in REDCap's **Logging** page like any other change. |
| Verification history | The module's own log, kept separate from REDCap's Logging page: who entered each first entry form, locks and unlocks, mismatch attempts, flags, settlements (choice and reason), resets, status changes, deletions it could detect, clears, and blocked saves. |
| Deletions | Fully recorded only in REDCap's **Logging** page. The module records what it can see: see *Deleting forms after verification* in section 9. |

**What the module log doesn't contain:** data values. Entries record events (field X didn't match on attempt 1), never the values themselves. The exception is the free-text reasons people type.

**Who can see the history**
- The Entry Verification page: users with Project Design rights and listed reviewers.
- The raw log tables: REDCap administrators.

**Clearing the history**
- **Who can:** Project Design users in Development; administrators only after that.
- **Confirming:** you type the project ID.
- **What's kept:** each clear leaves a permanent note (who, when, project status, number of entries removed).

[↑ Back to contents](#contents)

---

<a id="reference"></a>

## 11. Reference

### 11.1 Supported field types

| Field type | Verified? | Compared as |
|---|---|---|
| Text: no validation | Yes | Text, ignoring extra spaces (and case, unless the setting is on) |
| Text: integer or number (any decimal places, comma decimals) | Yes | Number, so `70.5` = `70.50` |
| Text: date, datetime, datetime with seconds (any format) | Yes | Date, so `2/3/2024` = `02-03-2024` = `2024-02-03` (in the field's own date order) |
| Text: other validations (email, phone, zip, time…) | Yes | Text |
| Notes box | Yes | Text |
| Dropdown (including autocomplete), radio, yes/no, true/false | Yes | Choice code |
| Checkboxes | Yes | Set of checked codes, in any order |
| Slider | Yes | Number |
| Dynamic SQL field | Yes | Stored value |
| Calculated field, `@CALCTEXT`, `@CALCDATE` | No | Verified through their inputs |
| File upload or signature | No | – |
| Descriptive text | No | – |

**Blanks and missing-data codes**
- **Blank vs. blank:** a match.
- **Blank vs. a value:** a mismatch.
- **Missing-data codes:** compared like any other value. They're accepted in date and number fields when settling.

### 11.2 What the module does to form status

| Event | Effect |
|---|---|
| Verification form saved | First entry form locked, as long as it has data. |
| Verification form saved with every checked field matching | Verification form set to **Complete**, unless *Don't change the form status automatically* is on. Verification logged with date, time and user. |
| Verification form saved as Complete with any mismatch, or with no first entry | Set back to **Incomplete**, unless *Don't change the form status automatically* is on. |
| Verification form saved fully verified, with *Also set the first entry form to Complete* on | First entry form(s) set to **Complete** (survey first entry forms are skipped). Logged. |
| First entry form saved after its verification form was saved | Verification form set to **Incomplete**, and a reset is logged. |
| Either form, or the record, deleted | Lock released. Mismatch counts and "who entered" start fresh for that form. |

Complete means verified: the module sets a verification form to Complete when every checked field matches and removes it when they don't. It only changes a first entry form's status if you turn on *Also set the first entry form to Complete when verified*, and then only to set it Complete after a full verification.

### 11.3 Action tag

```
@VERIFY-ENTRY="first_entry_field_name"
```

Double quotes, single quotes or no quotes all work. Put it on the **verification** field and name the **first entry** field.

[↑ Back to contents](#contents)

---

<a id="faq"></a>

## 12. FAQ

**Can the verifier just copy the first entry?**
Not without access to the first entry form, which section 4.4 removes. Values are only shown after a blind re-check fails, and every reveal is logged.

**Why was a field cleared after I typed it?**
It didn't match, so it was cleared for a blind re-check. Re-enter it from the source document.

**I typed the same value twice and it still says it doesn't match.**
Then one of the two entries really is wrong. Look at the source document carefully and choose the correct value in the pop-up (or wait for a reviewer).

**Can I verify a form that hasn't been entered yet?**
You can type into the verification form, but nothing is checked until the first entry exists. The form shows a banner saying so.

**Does this replace REDCap's built-in Double Data Entry module?**
It's a different approach. REDCap's built-in Double Data Entry module creates two separate records, which a reviewer compares after both are finished. This module works within one record and catches mismatches while values are being entered. Don't use both on the same forms.

**Can one person do both entries?**
Only if an administrator allows it. See [Workflow D](#workflow-d).

**What happens to the verification history when I copy a project?**
The module's log stays with the original project, so the copy starts with an empty history. Check the copy's module settings, such as the reviewer list.

[↑ Back to contents](#contents)

---

<a id="changelog"></a>

## 13. Changelog

- **1.2**
  - Security: page settings and report data (which include field labels and free-text reasons) are no longer written into JavaScript. They're placed in an escaped HTML attribute with `$module->escape()` and read with `JSON.parse`. This resolves the Psalm *TaintedTextWithQuotes* finding.
- **1.1** (first public release)
  - Version numbers are now two-part: 1.1, 1.2, 1.3 and so on. REDCap treats 1.1 as newer than every 1.0.x test version.
  - New optional setting *Also set the first entry form to Complete when verified* (off by default; survey first entry forms are skipped).
  - Request values checked on data entry saves (form, event, record, instance, delete button) are now read through PHP's input filters and validated, and the delete button is matched exactly.
  - **Complete means verified:** a verification form saved as Complete with any mismatch (or no first entry) is set back to Incomplete. The save warning says so.
  - Deleting a form with *Delete data for this form* is logged with who did it. Deletions made other ways are listed when they're noticed. New **Deleted forms** table on the Entry Verification page.
  - Fix: *Delete data for this form* on a verification form no longer triggers the save warning.
  - README: warning about deleting forms after verification and the limits of deletion logging.
- **1.0.9**
  - When a verification form is saved with every checked field matching, it's set to **Complete** and the verification is logged.
  - A green **Form verified** banner shows the date, time and verifier.
  - New setting *Don't change the form status automatically* for projects that set the status themselves.
- **1.0.8**
  - Fix: on early saves, **Re-check them** started a re-check pop-up for every unmatched field in turn, including blank ones, with no way back to the form.
  - The save warning now separates fields that don't match from fields not entered yet, and offers **Return to the form** (marks the fields and jumps to the first) or **Save anyway**.
  - Blank verification fields are now "not entered yet": never checked or counted as mismatch attempts.
- **1.0.7**
  - Fix: a verification form that had never been opened could be treated as already saved, because REDCap can report a never-opened form as "Incomplete". Saving a new first entry then logged a false reset, and the verification form showed every field as "no longer matching".
  - A form now counts as entered only if it's marked Unverified or Complete, or at least one of its fields has a value (the record ID and calculated fields don't count).
  - This also affects the report's open mismatches, locks, and "no first entry" detection.
- **1.0.6**
  - Changing a first entry form through its survey after verification resets the verification form. It shows as "via survey" on the report and the verification form's banner.
  - Setup warnings for verification forms enabled as surveys, and for first entry surveys that let respondents return or edit.
- **1.0.5**
  - **Clear verification history** button: Project Design rights in Development, administrators only after that.
  - Confirmation by typing the project ID, and a permanent note for each clear.
- **1.0.4**
  - Handles deleted forms and records: locks only apply while both forms have data, and history starts fresh after a delete.
  - Lock now placed when the verification form is saved.
  - Nothing is compared when the first entry is empty, and the report shows one **No first entry** row.
- **1.0.3**
  - Saving an unlocked first entry form resets its verification form to Incomplete.
  - Banner on the verification form listing fields that no longer match.
  - **Verification forms reset** table.
- **1.0.2**
  - Setting to make the reason optional.
  - **Settled mismatches** table, with filters and CSV download.
- **1.0.1**
  - Dates typed as `2/3/2024`, and invalid values, handled.
  - Autocomplete dropdowns, sliders and date pickers checked reliably.
  - `BVE.debug('field')` added for troubleshooting.
- **1.0.0**
  - First version.

**Troubleshooting tip:** if a field doesn't seem to be checked, open the verification form, enter a value in that field, click elsewhere, open the browser console (F12), and run `BVE.debug('field_name')`. It shows what the module reads from the page for that field.

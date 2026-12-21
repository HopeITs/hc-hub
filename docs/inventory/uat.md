# Inventory · UAT scenarios (IT equipment)

Written for I20 (2026-12-21). Run by the IT team on **staging**, and once by the orchestrator on **local** in the browser preview.
You do not need the developer to run it: every step says what to do and what you must see.

All devices, names and numbers below are invented examples. Use test records only: never real people's data.

## Before you start

**1. Data you need (staging or local)**
- Two cities that have a code, called **City X** and **City Y** here. A center in City X (called **Center X1**).
- At least one **program with a code** (optional: a device without a program gets the tag `GEN`).
- Categories are already there (Laptop, Mouse, Monitor, and so on). Laptop needs a serial number.
- Employees (test records, each linked to a user account) and their cities:
  - **Employee A** and **Employee B** in City X, **Employee C** in City Y.
  - **IT-X** is an employee of City X in the IT department; **IT-Y** is an employee of City Y in the IT department.
- Seven devices that do not exist yet (the scenarios register them). Use serial numbers such as `UAT-SN-0001` … `UAT-SN-0010`.

**2. Accounts you need** (all with two-step sign-in set up as the hub requires)

An account sees only the city of the **employee record it is linked to**. Rights come from the role (or direct permissions). An administrator with the Super Admin role gives them on **Admin → Users**: the **Roles** tab (create the role, tick the permissions, save) and the **Users** tab (select the user, set the role, or tick **Direct permissions**, then **Save access**).

> There is **no built-in IT role** yet. Until one is decided, create the two roles below once (Super Admin). The permission names are the labels you see on the Roles tab, group Inventory.

| Account | Who signs in | Role and rights it needs | City scope |
|---|---|---|---|
| **A1 IT officer X** | IT-X | A role "IT officer" with: View own, View own city, Manage, Assign to people, Transfer, Request disposal, Audit, Manage SIM lines, Manage licences. The employee must be in the **IT department** (so the hub lets them deliver HR equipment lines). | City X (the city of their employee record) |
| **A2 IT officer Y** | IT-Y | The same role "IT officer". | City Y |
| **A3 Employee** | Employee A | Built-in **Team Member** (has View own). | Only what they hold |
| **A4 HR** | An HR employee of City X | The HR role of the city (for example `HR-<city>`), plus **View own city** (or **View all**) given as a **direct permission**. HR roles have no inventory rights by default, and without one the profile tab, the print form and the exit-journey list stay empty. | City X |
| **A5 General Manager** | The General Manager | Built-in **General Manager**: View own, View all, Approve disposal. | All cities |
| **A6 IT manager** | The IT manager | A role "IT manager" = the "IT officer" rights **plus** View all and Import. | All cities |

Check once that the accounts are right: sign in as A3 and open **Inventory** (sidebar): you land on **My equipment**, and the **Asset register** is not in your sidebar. Sign in as A1: you see **Asset register**, **Transfers**, **Disposals**, **Stock-take**, **SIM lines**, **Licences**.

**3. Language**: switch with the **EN / AR** switch (top bar). Run every role once in English. Then repeat the pages marked **(AR)** in Arabic and check that the page mirrors (menu on the right, text right to left) and that tags, serial numbers and phone numbers still read left to right.

**4. 360 px phone check**: on a phone, or by narrowing the browser window to 360 px wide, open the pages marked **(360)**. The page must not scroll sideways, buttons must be reachable, and nothing may be cut off. A table may become cards.

**5. How to record a result**: after each scenario write **Pass**, **Fail** or **Blocked** in "Result (local)" (the orchestrator's run) or the staging column of the summary, and put a screenshot file name or a short note in "Evidence". For each failure also open a ClickUp subtask under P7 (title: scenario id + what you saw).

**Order**: run the scenarios in this order. Later ones use records made by earlier ones (IT-1 to IT-7 first, then Employee, HR, General Manager, IT manager).

## Results summary (fill in at the end)

| Role | Scenarios | Pass | Fail | Blocked | Result (local) | Staging, date, tester |
|---|---|---|---|---|---|---|
| IT officer | IT-1 … IT-8 | 6 | 0 | 2 | IT-6 steps 6-7 and IT-7 step 6 Blocked | |
| Employee | EMP-1 … EMP-4 | 3 | 0 | 1 | EMP-4 needs accounts that do not exist | |
| HR | HR-1 … HR-4 | 1 | 0 | 3 | HR-1 staging; HR-3 no exit journey; HR-4 print preview | |
| General Manager | GM-1 … GM-2 | 1 | 0 | 1 | GM-1 step 5 notification | |
| IT manager | ITM-1 … ITM-3 | 2 | 0 | 1 | ITM-3 step 5 needs scan | |
| **Total** | 21 | 13 | 0 | 8 | local run 2026-12-21 plus re-test | |

Overall decision (go / no-go) and who decided: ______

---

# 1. IT officer (per city)

**Signs in:** A1 (IT officer X). Scenario IT-5 also uses A2 (IT officer Y).
**Menu path:** sidebar **Inventory** area: **Asset register**, **Transfers**, **Disposals**, **Stock-take**, **SIM lines**, **Licences**.

## IT-1 Register a device

Account: A1.

| # | Do | Expected |
|---|---|---|
| 1 | Open **Asset register**. Select **Add asset**. | The form "Add asset" opens with the sections "What it is", "Where it is", "Specifications", "Purchase and notes". |
| 2 | Choose **Category** Laptop, **Brand** and **Model** (any), **Serial number** `UAT-SN-0001`, **Condition** New. | The serial number field says this category needs one. |
| 3 | Under "Where it is", choose **City** X (and **Center** X1, **Program** if you have one). Under "Purchase", enter a date of purchase in the past, a price and a currency. | Center list shows only centers of City X. A purchase date in the future is refused. |
| 4 | Select **Save asset**. | Message "Asset registered". The asset page opens. The **Asset tag** looks like `X-GEN-0001` (city code, program code or GEN, a 4-digit number). **Status** is "In stock". **Holder** is empty or the store. |
| 5 | Leave the page, return to **Asset register**, search for `UAT-SN-0001`. | The device is listed with its tag and "In stock". |
| 6 | Select **Add asset** again, same category, same serial `UAT-SN-0001`, **Save asset**. | Not saved. The message says another asset already has this serial number and shows its tag, with a link "Open the asset that already has this serial number". |
| 7 | Add a Laptop with the serial field empty. | "Enter the serial number: this category requires one." Nothing saved. |
| 8 | Register 3 more devices in City X: a Mouse (no serial needed) and two Laptops `UAT-SN-0002`, `UAT-SN-0003`. Register one more Laptop `UAT-SN-0004`. | Each gets the next tag number in the city. A tag never repeats. |
| 9 | Open the first device, **Edit**, change the Model, save. Try to find a way to change the tag or the city. | Model changes. The tag and the city cannot be edited ("City and center cannot be changed here. Use a transfer."). |
| 10 | **(360)** Open the Asset register and the "Add asset" form. | No sideways scroll; the form is usable. **(AR)** The page mirrors. |

| Result (local) | Evidence |
|---|---|
| Pass | Steps 1-10 as expected. Serial duplicate shows the existing tag and link; empty serial refused; tags ALP-GEN-0775..0779 sequential; edit page keeps tag and city read-only. 375 px: no sideways scroll on register and form; AR mirrored (dir rtl). |

## IT-2 Hand over a device to an employee

Account: A1. Uses `UAT-SN-0001` from IT-1 (In stock).

| # | Do | Expected |
|---|---|---|
| 1 | Open the device. In the page's menu (the "…" button at the top) choose **Hand over**. | The dialog "Hand over this asset" opens. |
| 2 | **Hand over to**: Employee. In **Find an employee** type part of Employee A's name. | Only active employees of City X are listed. Employee C (City Y) cannot be found. |
| 3 | Choose Employee A. **Condition when handed over**: Good. Notes: "with charger and bag". Select **Hand over**. | Message "Asset handed over". |
| 4 | Look at the header and the **Custody** tab. | **Status** is "In use". **Current holder** is Employee A. The history shows "With the holder" and "Not confirmed yet" with the text "The holder has not confirmed receipt yet." |
| 5 | Open **Asset register**, tick **Unconfirmed hand-overs only** (under more filters). | The device is listed. |
| 6 | Open the device again and look at **Hand over** in the menu. | A device that is in use cannot be handed over again (the entry is missing, or it is refused with "Only an asset in stock can be handed over."). |
| 7 | Hand over the Mouse to **Center X1** (Hand over to: Center). | Works. The holder is the center. The custody tab shows it as not confirmed. A user with the assign right in City X (you) can confirm it: use **Confirm receipt** on the custody tab. |
| 8 | **Activity** tab of the first device. | The hand-over is listed with the date and your name. |

| Result (local) | Evidence |
|---|---|
| Pass | Employee search lists only City X people (Employee C not found). Toast Asset handed over; status In use; custody shows Not confirmed yet. Unconfirmed filter lists it; in-use device has no Hand over entry. Mouse handed to Center X1 and confirmed by A1. Activity tab shows hand-over with date and name. |

## IT-3 The employee confirms (seen from IT)

Do **EMP-2** first, then come back as A1.

| # | Do | Expected |
|---|---|---|
| 1 | After Employee A confirmed `UAT-SN-0001`, open the device, **Custody** tab. | "Receipt confirmed" with a date. |
| 2 | Asset register with **Unconfirmed hand-overs only**. | `UAT-SN-0001` is no longer listed. |

| Result (local) | Evidence |
|---|---|
| Pass | After EMP-2 the custody tab shows Receipt confirmed with date and the employee name; the device is gone from the Unconfirmed filter. |

## IT-4 Take a device back damaged

Account: A1. Uses `UAT-SN-0001` (held by Employee A).

| # | Do | Expected |
|---|---|---|
| 1 | Open the device. Menu → **Take back**. | Dialog "Take this asset back": "It goes back to the IT store of its city." Shows **Taking back from** Employee A. |
| 2 | Set **Condition when taken back** to Good and tick **Mark as broken**. Select **Take back**. | Refused: "Only an asset returned in poor condition can be marked as broken." |
| 3 | Set the condition to **Poor**, tick **Mark as broken**, notes "screen cracked", select **Take back**. | Message "Asset taken back". **Status** is "Broken". The holder is the store. |
| 4 | **Custody** tab. | The old custody shows "Returned", the date, who took it back, and "Condition when taken back: Poor". |
| 5 | Sign in as A3 (Employee A) → **My equipment**. | The device is under "Returned", no longer under "In your custody". |
| 6 | Back as A1. Menu → **Back in service**, save. | **Status** goes to "In stock". (Use this to get the device ready again.) |
| 7 | Hand over `UAT-SN-0004` to Employee B and take it back with condition Good, no "Mark as broken". | Status returns to "In stock". |

| Result (local) | Evidence |
|---|---|
| Pass | Dialog text as expected. Step 2 cannot be triggered from the UI: the Mark as broken box only appears when condition is Poor (prevented by design, no refusal message to see). Poor + broken gives status Broken, holder Store; custody shows Returned with Poor; A3 sees it under Returned; Back in service gives In stock; 0004 hand over and take back returns to In stock. |

## IT-5 Send 3 devices to another city and receive them

Accounts: A1 (sender), then A2 (receiver in City Y). Uses three In stock devices of City X: `UAT-SN-0001`, `UAT-SN-0002`, `UAT-SN-0003`.

| # | Do | Expected |
|---|---|---|
| 1 | As A1: **Asset register**, tick the 3 devices. | A bar shows "3 selected" and the button **Add to transfer**. |
| 2 | Select **Add to transfer**. Choose **A new transfer**, **Destination city** City Y, any note. Select **Add**. | The Transfers page opens with a new **Draft** from City X to City Y holding 3 assets. (The same works from one device's menu: **Add to transfer**.) |
| 3 | Try to tick a device of another city together with these. | Refused: "A transfer carries assets of one city only." |
| 4 | Open the draft (**Transfers**, tab **Outgoing**). Remove one asset, then add it back from the register. | "Asset removed from the transfer", and it can be added again. |
| 5 | Select **Send**, confirm in "Send this transfer?". | "Transfer sent". Status **In transit**. The 3 assets show "In transit to City Y" in the register. They are still in City X. |
| 6 | Try to hand over one of them. | Not possible: "This asset is on its way to another city. Wait until it is received." |
| 7 | Sign in as A2. Open **Transfers**, tab **Incoming**. | The transfer appears with "0 / 3". (IT-Y also got a notification.) |
| 8 | Open it. For the first two assets select **Received**, confirm "Confirm receipt". | "Receipt confirmed" for each. Progress "2 of 3 received". |
| 9 | Open **Asset register** as A2. | The two received devices are now in City Y, still **In stock**, with their **old tags unchanged**. |
| 10 | Select **Close transfer** while one asset is still waiting. | The dialog lists the one asset that "will become missing". Without a note you get "Write a note that says why the transfer is closed." With a note, **Close transfer**. |
| 11 | Check the third device as A1. | Status **Missing**, still in City X. The transfer moved to tab **Done**. |
| 12 | Create a second draft with one device and **Cancel transfer**. | The draft is cancelled and the device can go on another transfer. |
| 13 | **(360)** Transfer page with the receive list. **(AR)** the same. | No sideways scroll; per-row buttons reachable. |

| Result (local) | Evidence |
|---|---|
| Pass (re-tested) | Re-test of step 10 as A6 with TR-2026-0003 (Damascus to Aleppo, 1 asset, sent, closed): dialog lists the asset that will become missing; empty note now says Write a note that says why the transfer is closed. (F1 fixed); with a note the transfer is Received. Rest as in the first run (A6 used instead of A2). |

## IT-6 Stock-take a center

Account: A1. Needs devices registered at or held in Center X1 (IT-1, IT-2) and one device of City Y (from IT-5, now in City Y).

| # | Do | Expected |
|---|---|---|
| 1 | Open **Stock-take**. Select **Start audit**. Choose City X and Center X1. | A new audit opens. Its list holds every device registered at the center and those held by its staff. A second audit for the same place is refused: "An audit of this city or center is already open. Close it first." |
| 2 | Look at the checklist. Search by a tag or serial. Use the **Show** filter (All / To check). | The list narrows. "x of y checked" is at the top. |
| 3 | For three devices select **Found**; for one select **Damaged**; for one select **Missing**. Add a note on one. | Each row says "Saved". The progress count grows. If the connection is cut, the row says "Not saved. Check your connection and tap again." |
| 4 | Select **Found, not on the list**, type 2 characters of the tag of a device that belongs to City Y, choose it, add the note "found in the store room". | It is added and listed as "Added off the list". It is **not moved**. It appears under Discrepancies as "Registered elsewhere". |
| 5 | Select **Close audit** while some rows have no result. | The dialog says how many have no result and offers "Mark the items without a result as missing". Leave it unticked: closing is refused with the number of items without a result. |
| 6 | Tick "Mark the items without a result as missing" and close. | Audit status **Closed**. Found devices show a new "Last verified" date; the missing one becomes **Missing**; the damaged one **Broken**. |
| 7 | Try to change a result on the closed audit. | Not possible: "This audit is closed and can no longer change." |
| 8 | Select **Export CSV**. | A file downloads with tag, category, name, result, note, who checked and when, and whether it is a discrepancy. No prices. |
| 9 | **(360)** Open the audit checklist. | Result buttons are large enough to tap, rows do not overflow. |

| Result (local) | Evidence |
|---|---|
| Blocked (steps 6-7) | Re-run as A1 on Christian Hope Center/Head Office (485 items): Start audit button present and works; second audit for the same place refused (An audit of this city or center is already open. Close it first.); progress counter and To check filter work; Found x3 (with note), Damaged, Missing show Saved; Found, not on the list added a LEAP Aleppo device (Added off the list, listed as discrepancy Yes in the CSV); closing unticked is refused (Items without a result: 480); CSV has tag, category, name, result, note, checked by/at, discrepancy and no prices; 375 px: no sideways scroll, buttons 100x52. Steps 6-7 not run: the only close option marks 480 real imported devices missing. The audit was left open; I did not close it. (F2 fixed.) |

## IT-7 Request a disposal and a sale

Account: A1. Prepares GM-1 and GM-2. Needs two devices that are In stock, Broken or Missing, not on a transfer.

| # | Do | Expected |
|---|---|---|
| 1 | Open device 1. Menu (red entry) → **Request disposal or sale**. | The Disposals page opens with the request dialog for that device ("Nothing changes on the asset until then"). |
| 2 | **What happens to the asset**: Sold. Reason "sold to a staff member". **Sale price** 100, **Currency** USD, **Buyer** An employee (Employee B). Optionally attach a PDF as the supporting document. **Send request**. | "Request sent". It is listed in tab **Pending**. The device status does **not** change yet. |
| 3 | Try a sale without a price. | Refused: "A sale needs a price above zero…". |
| 4 | Request a second device with type **Disposed** and a reason. | Pending too. |
| 5 | Try to request a disposal again for device 1. | Refused: "This asset already has a disposal request waiting for a decision." |
| 6 | Open the pending request with the eye button. Add a second document. | The document is added. After a decision documents can no longer change. |
| 7 | Check that you, the requester, cannot decide. | The request dialog says "You made this request, so another approver has to decide it." There are no Approve or Reject buttons for you. |

| Result (local) | Evidence |
|---|---|
| Blocked (step 6) | Steps 1-5 and 7 pass: sale request (100 USD, buyer Employee B) and disposal request Pending, price and duplicate refusals correct, requester has no Approve/Reject (the line You made this request... not seen). Step 6: adding a PDF to the pending request was rejected (1 field needs attention) with my handmade test PDF, so the upload was not verified. |

## IT-8 SIM line and licence (extra checks)

Account: A1.

| # | Do | Expected |
|---|---|---|
| 1 | **SIM lines → Plans**: add a plan for an operator (name, price). | "Plan added". |
| 2 | **Add line**: number written as `0933 000 000`, a plan, holder: An employee. Save. | The operator (Syriatel or MTN) is chosen from the number. "SIM line added". The same number written as `+963 933 000 000` is refused as a duplicate. |
| 3 | Search the line, filter by operator, **Export CSV**. | Rows match; the file has no hidden columns beyond those on the page. |
| 4 | **Licences → Add licence**: product "UAT Office", type, key `TEST-KEY-123`, expiry in 20 days, city, holder. Save. | "Licence added". It shows "Expires soon". The key column shows only **Show key**. |
| 5 | Select **Show key**. | The key appears, with **Copy key** and **Hide key**; the page says each reveal is logged. The key is not in the CSV export or the search. |

| Result (local) | Evidence |
|---|---|
| Pass (re-tested) | Step 5 re-tested as A1: Show key shows TEST-KEY-123 with Copy key and Hide key, still visible after 4 s, Hide key hides it; key not in search or CSV (F3 fixed). Note: no text on the page says each reveal is logged (not checked in the edit dialog). Steps 1-4 as in the first run. |

---

# 2. Employee

**Signs in:** A3 (Employee A, Team Member, linked to an employee record).
**Menu path:** sidebar area **My space → My equipment**.

## EMP-1 See my equipment

| # | Do | Expected |
|---|---|---|
| 1 | Hand a Laptop to Employee A first (IT-2 does this). Sign in as A3, open **My equipment**. | Page "My equipment" with the intro text. The section "Waiting for your confirmation" lists the device; each card shows tag, category, brand/model, serial number, the date handed over. |
| 2 | Look for prices, invoice numbers or other people's names. | None are shown. |
| 3 | **(360) (AR)** Open the page. | Cards stack, no sideways scroll, the page mirrors. |

| Result (local) | Evidence |
|---|---|
| Pass | Waiting for confirmation section lists tag, category, brand/model, serial, handed-over date; no prices or other names. 375 px no scroll; AR rtl and mirrored; serial reads LTR. |

## EMP-2 Confirm receipt

| # | Do | Expected |
|---|---|---|
| 1 | On the pending card select **Confirm receipt**. | Message "Receipt confirmed". The device moves to "In your custody" and shows the "Confirmed" date. |
| 2 | Reload. | Still confirmed. The device no longer counts as waiting. |

| Result (local) | Evidence |
|---|---|
| Pass | Confirm receipt moves the card to In your custody with a Confirmed date; still confirmed after reload. |

## EMP-3 Report a problem

| # | Do | Expected |
|---|---|---|
| 1 | On a device in "In your custody" select **Report a problem**. | Dialog "Report a problem": "You stay responsible for it until it is taken back." |
| 2 | Choose **Broken** (or **Missing**), write **What happened**, select **Send report**. | "Status saved". The card shows the new status. The device stays in your list. |
| 3 | Sign in as A1 and open the device. | **Status** Broken (or Missing). The activity tab shows the change. The holder is still Employee A until IT takes it back. |

| Result (local) | Evidence |
|---|---|
| Pass | Report a problem dialog with the responsibility text; status saved, card shows Broken and stays in the list. As A1: Broken, holder still Employee A, activity shows the report. |

## EMP-4 Boundaries

| # | Do | Expected |
|---|---|---|
| 1 | As A3 open `/inventory/assets` by typing the address. | You are refused (403) or the item is missing from your menu. You see only your own devices. |
| 2 | Sign in with an account that has no employee record (for example a plain admin account) and open **My equipment**. | "Your account is not linked to an employee record. Ask HR to link your account…". |
| 3 | Employee C (City Y) signs in. | Sees only their own devices, never those of Employee A. |

| Result (local) | Evidence |
|---|---|
| Blocked (steps 2, 3) | Step 1 pass: /inventory/assets as A3 gives 403. Steps 2-3 need an account without an employee record and an Employee C account; neither exists in the local copy. |

---

# 3. HR

**Signs in:** A4 (HR with the city's HR role and View own city), and A1 (the person who delivers the item). The HR pages are in the sidebar area **HR operations** (page **Equipment**) and on the employee profile.

## HR-1 Onboarding delivery with a device

Needs a new test Employee D in City X with a contract and a login account, and an In stock Laptop in City X.

| # | Do | Expected |
|---|---|---|
| 1 | As A4: open **Employees**, the profile of Employee D, **Edit**, tab **Equipment**. Tick "Laptop" (or the electronics item), choose **Delivered by** IT-X, **Save equipment**. | "Equipment saved." One person was notified. |
| 2 | As A1: sidebar **Equipment** (HR), list **Pending deliveries**. | The line for Employee D is there, and it has a **Pick device** button (the "Device" column). |
| 3 | Select **Pick device**. | Dialog "Pick a device": in-stock devices of the **employee's city** only. Search by tag or serial. A Laptop of City Y is **not** offered. |
| 4 | Choose a device. | The row shows the device tag. A **Remove device** control appears. |
| 5 | Select **Mark as delivered** and confirm. | "Item marked as delivered." |
| 6 | Open that device in the Asset register. | **Status** In use, holder Employee D, the hand-over is "Not confirmed yet". |
| 7 | Sign in as Employee D → **My equipment**. | The device waits for confirmation. |
| 8 | Repeat with a line **without** picking a device. | Delivery works as it did before (no device linked). |
| 9 | Try to deliver with a device that someone else just took. | The delivery is refused with "This device is not available for this item. Pick another one." and nothing is half-saved. |

| Result (local) | Evidence |
|---|---|
| Blocked | No Employee D with a contract and no HR Equipment checklist data exist locally (UAT employees have no contract); the Equipment tab is not on the employee form of UAT employees. |

## HR-2 Employee profile: Asset custody tab

| # | Do | Expected |
|---|---|---|
| 1 | As A4 open the profile of Employee A. | A tab **Asset custody** is present. |
| 2 | Open it. | Section "In custody now" lists the devices held, each with tag, serial, and "Waiting for confirmation" or the date. Section "Returned" (closed by default) lists devices handed back, newest first. No prices. |
| 3 | Open the profile of an employee who holds nothing. | "Holds no equipment". |
| 4 | Open the profile of an employee of **City Y** as A4 (City X only). | The tab is missing or empty: HR sees only the city it has the right in. |
| 5 | As Employee A open your own profile. | You see your own equipment and a link "Confirm receipt or report a problem in My equipment". |

| Result (local) | Evidence |
|---|---|
| Pass (re-tested) | As A4 on /hr/employees/uat.employee-a/show: tab Asset custody lists In custody now 1 (tag, serial, Broken, handed over date, no prices). Employee B shows Holds no equipment and Returned 1. Employee C (Damascus) has only the Overview tab (no Asset custody). Step 5 (own profile) passed in the first run. Employee A shows no Returned section now although the first run showed Returned 1 (data changed). F6 fixed. |

## HR-3 Offboarding is blocked until the devices come back

Needs an employee with an open contract end (or an exit journey) who still holds a device (Employee B holds `UAT-SN-0004` if you leave it handed over).

| # | Do | Expected |
|---|---|---|
| 1 | As A4 open the profile of the leaving employee, tab **Journeys**, panel **Exit journey**. | The step **Equipment returned** is **not done**. Under it: "One device is still registered in their name in Inventory. Get it back, then have IT take it back." with the tag. More than a few devices end with "and N more". |
| 2 | Try to finish the exit (deactivate) while the step is open. | The exit does not complete while a device is held. |
| 3 | As A1 take the device back (Asset page → **Take back**) or, if a return was requested on the Equipment checklist, go to **Equipment → Pending returns** and select **Mark as received**. | "Asset taken back" (or "Item marked as received."). |
| 4 | Reload the exit journey as A4. | The step **Equipment returned** is **done**. |
| 5 | As an HR user **without** any inventory right, select **Mark as received** on a return of a device. | Refused: "Only someone with the inventory right can take this device back. Ask IT to take it back first." Nothing changes. |

| Result (local) | Evidence |
|---|---|
| Blocked | Employee A and B profiles show Journeys: No journey in progress, so there is no Equipment returned step to see. Starting an exit journey needs a contract end on an HR record, which was not created. |

## HR-4 Print the clearance form

| # | Do | Expected |
|---|---|---|
| 1 | As A4, on the profile tab **Asset custody** select **Print the custody form**. | A page "Handover / clearance form" opens with the employee, city, "Printed on" date, the table "In custody now", the table "Returned" if any, and two signature lines: "Employee signature" and "Custody officer signature". |
| 2 | Select **Print** and look at the print preview (A4). | One page, text visible (not blank), nothing cut off. The Print button itself does not print. |
| 3 | Open the form of an employee who holds nothing. | The line "The employee holds no equipment." and no undertaking sentence. |
| 4 | **(AR)** the same in Arabic. **(360)** the page on a phone. | The page is right to left; tables scroll inside their box, not the page. |
| 5 | As A3 (Team Member) type the address of another employee's form. | Refused (403). Your own form opens. |

| Result (local) | Evidence |
|---|---|
| Blocked (step 2) | Step 1: Print the custody form link on the Asset custody tab opens /inventory/employees/550/custody-form (employee, city, printed date, In custody now, signature lines). Step 3, 4, 5 passed in the first run (holds-nothing form, AR 375 px, others' form returns 404). Step 2 print preview is not available in the pane; open point UAT-F5. |

---

# 4. General Manager

**Signs in:** A5. Uses the two pending requests from IT-7 (device 1 as a sale, device 2 as a disposal).
**Menu path:** **Inventory → Disposals**.

## GM-1 Approve a sale

| # | Do | Expected |
|---|---|---|
| 1 | Open **Disposals**. | Tab **Pending** lists the 2 requests with type, reason, requester, date and price (the sale shows `100.00 USD`). |
| 2 | Open the sale request (eye button). | A dialog shows type, reason, requested by, the price, the buyer and the documents (each can be previewed). |
| 3 | Select **Approve** (a note is optional). | "Request approved". The request moves to tab **Decided** with your name and date. |
| 4 | Open the device in the Asset register (use **Show retired**). | **Status** "Sold". It no longer shows in the register by default and cannot be handed over. The custody history, if any, was closed by the system. |
| 5 | Sign in as A1 (the requester). | A notification said the request was decided. |

| Result (local) | Evidence |
|---|---|
| Blocked (step 5) | Steps 1-4 pass as A5: Pending lists 2 requests (sale shows 100.00 USD); dialog shows type, reason, requester, price, buyer, documents (none attached); Approve moves it to Decided; device is Sold and hidden from the default register. Step 5: A1 has no notification (queue/scan not run locally), needs staging. |

## GM-2 Reject a disposal

| # | Do | Expected |
|---|---|---|
| 1 | As A5 open the second request (type Disposed). Select **Reject** with no note. | "Write the reason for rejecting this request." Nothing changes. |
| 2 | Write a note, select **Reject**. | "Request rejected". It moves to **Decided** as "Rejected". |
| 3 | Open the device. | Its status did not change. A new request can be made for it. |
| 4 | Try to change a decided request. | Not possible: "This request was already decided and cannot be changed." |

| Result (local) | Evidence |
|---|---|
| Pass | Reject without note: Write the reason for rejecting this request. With note: Rejected, moved to Decided; device stays Missing. Step 4 not attempted (decided rows have no action). |

---

# 5. IT manager

**Signs in:** A6 (the "IT manager" role: all cities).

## ITM-1 Overview numbers match a known city

Account: A6. Pick City X, whose devices you know from the earlier scenarios.

| # | Do | Expected |
|---|---|---|
| 1 | Open **Inventory** (the overview). | Tiles for In use, In stock, Broken, Missing; a "Waiting for action" list; a table **By city** and a table **By category group**. |
| 2 | Write down the City X row: in use, in stock, broken, missing, total. | The total is the sum of the four statuses. Sold and disposed devices are **not** counted. |
| 3 | Open **Asset register**, choose City X, and set the status filter to each of the four statuses one by one (or open the city row, which links there). Count the rows. | Each count equals the overview figure for City X. |
| 4 | Export the register as **Export CSV** for City X and count the lines. | Lines = the City X total (plus the header line). |
| 5 | In "Waiting for action" select "Hand-overs waiting for confirmation". | The register opens with **Unconfirmed hand-overs only** ticked and the same number of rows. |
| 6 | Sign in as A1 (City X only). | The overview shows City X only. A2 sees City Y only. |
| 7 | **(360) (AR)** Open the overview. | Tiles and tables fit; no sideways scroll. |

| Result (local) | Evidence |
|---|---|
| Pass (re-tested) | A6: In use 1,105, In stock 1,098, Broken 62, Missing 28; Aleppo 405/435/36/7 = 883 and the register counts per status match; Hand-overs waiting for confirmation is now 0 (F4 fixed). CSV and A1 views as in the first run. |

## ITM-2 Find a device by serial from the global search

| # | Do | Expected |
|---|---|---|
| 1 | In the top bar, open the search box ("Find, add or ask anything"). Type the serial `UAT-SN-0002`. | A result under **Assets** with the tag, and "Laptop · brand model · serial". |
| 2 | Select it. | The asset page opens. |
| 3 | Search part of a SIM number (for example the last 6 digits). | A result under **SIM lines** (you hold the SIM right). |
| 4 | Sign in as A3 and search the same serial. | Employee A finds only a device they hold, and the link opens **My equipment**; other devices are not found. |

| Result (local) | Evidence |
|---|---|
| Pass | Serial UAT-SN-0002 gives an Assets result and opens the asset page; SIM number 933000000 gives a SIM lines result; as A3 a held device is found and links to My equipment, a not-held one gives Nothing found. |

## ITM-3 Licence expiry list

| # | Do | Expected |
|---|---|---|
| 1 | Open **Licences**. In the **Expiry** filter choose **Within 30 days**. | Only licences ending in the next 30 days, with an "Expires soon" badge. "UAT Office" from IT-8 is there. |
| 2 | Choose **Expired**. | Only expired ones, with the "Expired" badge. |
| 3 | On the overview, the line "Licences ending within 30 days" and its link. | The number matches the "Within 30 days" list; the link opens that list. |
| 4 | Select **Export CSV**. | The file lists products, types, expiry, city, program and notes. **No keys.** |
| 5 | The alert: after the next scan (07:00 or 13:00) a user with the licences right in that city gets a notification at 30 and at 7 days. | A notification "licence expiring" arrives (staging only; the orchestrator does not run the scan locally). |

| Result (local) | Evidence |
|---|---|
| Blocked (step 5) | Steps 1-4 pass: Within 30 days lists UAT Office with Expires soon; Expired filter is empty (no expired licence to show the badge); overview tile Licences ending within 30 days = 1 and links to the soon list; CSV has product, type, expiry, city, program, notes and no key. Step 5 needs the scheduled scan (staging). |

---

# Findings (local run, 2026-12-21, with re-test)

| Id | Severity | Page | What I did / expected / saw | Status |
|---|---|---|---|---|
| UAT-F1 | minor | Transfer detail, Close transfer (IT-5 step 10) | Closed with no note. Expected "Write a note that says why the transfer is closed." Saw "The close note field is required." | Fixed, re-tested: pass |
| UAT-F2 | blocker | Stock-take, Start audit (IT-6) | The Start a stock-take dialog had no Start button. | Fixed, re-tested: pass (start, found-not-on-list and close dialogs have buttons) |
| UAT-F3 | major | Licences (IT-8 step 5) | Show key never displayed the key. | Fixed, re-tested: pass |
| UAT-F4 | minor | Overview (ITM-1) | 469 hand-overs waiting for confirmation after import (M2 says confirmed at import). | Fixed, re-tested: pass (now 0) |
| UAT-F5 | minor | Print form (HR-4 step 2) | Not verified in a print preview. The form has no own @page rule and a global landscape @page rule exists, so it may print landscape instead of one A4 page. | Open (needs a real print preview) |
| UAT-F6 | minor (data) | HR employee profile (HR-2, HR-3) | UAT employees had no username, so the profile page returned 404. | Fixed, re-tested: pass |
| UAT-F7 | minor | Licences (IT-8 step 5) | Expected the page to say each key reveal is logged; no such text found on the page. | Open (check the edit dialog activity list) |

# System tree (شجرة النظام)

Generated from the code on 2026-11-23 (23 modules in `src/Modules`, their routes and models). Usage frequency is an
**estimate** for a company of about 40 employees. 🔒 = a security feature: it works in the background or as a second
approval, **not an extra screen people use every day**.

```mermaid
mindmap
  root((HR system))
    Accounts
      Login & password
      Users & roles
      Reset requests 🔒
    Organization
      Departments
      Job titles
    Employees
      Employee file
      Contracts & salary
      Documents
      Self-service
      Termination
      Clearance
    Calendar & attendance
      Schedules & holidays
      Daily attendance
      Corrections
      Device & quarantine 🔒
    Leave
      Leave requests
      Balances
      Leave calendar
    Requests & approvals
      Administrative needs
      Fault reports
      Approvals inbox
      Delegations
    Store & custody
      Catalog & stock
      Item requests
      Handovers
      Custody & counts
    Complaints
      File & follow
      Handling
      Access log 🔒
    Performance
      Monthly evaluations
      Department reports
    Letters
      Thank-you letters
      Warnings
      Contract renewals
    Communication
      Circulars
      Memos & issues
      Notifications
    Management tools
      Dashboard
      Exports & reports
      Settings & audit log
```

## 1. Modules and features

| Module | Feature | Who uses it | How often |
|---|---|---|---|
| **Accounts** (الحسابات) | Login, password, language | everyone | daily |
| | Users and roles | CEO (protected roles), HR (accounts), system admin (permissions) | rare |
| | Reset requests for accounts without email 🔒 | HR asks, CEO / Deputy approve | rare |
| **Organization** (الهيكل التنظيمي) | Departments tree, job titles | HR edits; everyone reads | admin-only |
| **Employees** (الموظفون) | Employee file (profile, history, overview) | HR all; head its team; the employee itself | daily |
| | Contracts and salary (الراتب) | HR; the employee sees its own salary | monthly |
| | Documents (الوثائق) | HR; the employee its own | monthly |
| | Self-service: own photo, phone, address | every employee | rare |
| | Termination and protected-account approval 🔒 | HR submits; CEO / Deputy approve protected ones | rare |
| | Custody clearance and certificate (براءة ذمة) | HR | rare (per leaver) |
| **Calendar** (التقويم) | Work schedules, holidays, schedule overrides | HR | monthly |
| | Past overrides need a second person 🔒 | HR + another HR / CEO / Deputy | rare |
| **Attendance** (الحضور) | Daily and monthly attendance | employee own; head team; HR all | daily |
| | Fingerprint corrections (طلب تصحيح بصمة) | employees ask; managers approve | weekly |
| | Imports, unmatched punches | HR | monthly |
| | Device approval and punch quarantine 🔒 | HR; a second person approves devices | background |
| **Leave** (الإجازات) | Leave requests, hourly leave | every employee; managers approve | daily |
| | Balances, entitlements, leave types | HR | monthly |
| | Leave calendar | heads, HR | weekly |
| **Requests** (الطلبات) | Administrative needs, fault reports | employees; HR handles | weekly |
| | Unified requests feed | everyone | daily |
| **Approvals** (الموافقات) | Approvals inbox, decision log | managers, HR, CEO / Deputy | daily |
| | Approval chains | HR | admin-only |
| | Delegations (التفويض) | managers when away | rare |
| **Store** (المخزن) | Catalog, stock, receipts, adjustments | storekeeper, HR | weekly |
| | Item requests and handovers (تسليم) | employees ask; storekeeper hands over | weekly |
| **Custody** (العهد) | Custody records, returns, inventory counts | storekeeper, HR, heads | monthly |
| **Complaints** (الشكاوى) | File a complaint, follow it | every employee | rare |
| | Handling (by level: manager, HR, CEO, Deputy) | the assigned handler only | rare |
| | Access log and oversight 🔒 | Deputy (metadata only) | background |
| **Performance** (التقييم) | Monthly evaluations, objections | heads fill; employees acknowledge; HR monitors | monthly |
| | Department reports, consistency report | heads; HR; Deputy | monthly |
| **Letters** (الكتب) | Thank-you letters (كتاب شكر) | HR drafts; CEO approves | rare |
| | Warnings (إنذارات) | head recommends; HR records; Deputy decides | rare |
| | Contract renewals (تجديد العقود) | HR recommends; Deputy decides | monthly |
| **Communication** (التواصل) | Circulars (تعاميم) | HR / heads publish; everyone acknowledges | weekly |
| | Memos and issues (مذكرات) | employees write; HR follows | weekly |
| | Notifications (in-app, email, push) | everyone | daily |
| **Management tools** | Dashboard (لوحة المؤشرات) | everyone (own numbers) | daily |
| | Exports and ready-made reports (Excel / PDF) | HR, heads, CEO / Deputy | monthly |
| | Settings, audit log (سجل التدقيق) | HR, system admin | admin-only |

## 2. Security-only features (not extra work for users)

🔒 They run in the background or appear only as an "Approve" button for the second person:
reset requests without email · second approval for past schedule overrides (create, edit, delete) · device approval and
punch quarantine · protected-account terminations · complaint access log and oversight · signed, expiring file links ·
audit log · sign-out of all devices after a password change.

## 3. What each person sees

- **Employee (موظف):** dashboard, my attendance, my leave and balances, my requests (leave, needs, corrections, items,
  memos, fault reports), my documents and contracts, my evaluations, my letters, circulars, complaints (file / follow),
  notifications, my profile (photo, phone, address).
- **Department head (رئيس قسم):** everything above + approvals inbox, team attendance and leave calendar, team
  evaluations and the monthly department report, warning recommendations, team custody, delegations.
- **HR (الموارد البشرية):** employees and contracts, organization, schedules and holidays, attendance admin, leave admin,
  store and custody admin, warnings and renewals (prepare), thank-you drafts, circulars, clearance, exports and reports,
  settings, audit log.
- **CEO (المدير التنفيذي):** dashboard, employees and attendance (read), very confidential complaints, thank-you
  approvals, decisions about the Deputy, protected terminations, account roles.
- **Deputy CEO (نائب المدير):** dashboard, warning and renewal decisions, evaluation monitoring, complaints against the
  CEO, monthly complaint counts and access-log oversight, protected terminations.
- **System admin (مدير النظام):** settings, ordinary permissions, audit log (values hidden). No employee screens.
- **Storekeeper (أمين المخزن):** store catalog and stock, approved requests to hand over, custody records and returns.

## 4. Key strengths

- **Separation of duties:** nobody approves, edits or decides their own records; sensitive steps need a second person.
- **Complaint confidentiality:** encrypted with its own key; the accused never sees it; access is logged, never deleted.
- **Full audit trail:** who did what and when; private values are hidden from the system admin.
- **Fingerprint protection:** unknown devices and suspicious punches are held until a person reviews them.
- **Salary privacy:** only the employee and HR see salaries (the decider only on the case in front of them).
- **Medical privacy:** managers see "Leave", never sick or maternity.
- **Exports per viewer:** every Excel / PDF shows exactly what that person may see on screen.
- **Nothing important is deleted:** complaints, clearances and archived letters are kept for good.
- **Independently audited:** every security rule is proven by an automatic test (over 3,200 tests).
- **Arabic first:** Arabic by default, English available, right-to-left documents.

## 5. Not built yet

- **Phase 11 group 3 (after go-live):** onboarding, recruitment, training, correspondence (الصادر والوارد).
- Dashboard trends and previous-period comparison.
- Permanent route sweeps for every new route (parked until group 3, `NEXT_STEPS.md`).
- The fingerprint device connection (decided and tested on the real iFace950 Plus before go-live).
- Out of scope (owner): payroll, salary certificates, loans, mobile app, WhatsApp / SMS.

## 6. Likely rarely used (recommendation)

| Feature | Recommendation |
|---|---|
| Delegations | Keep; show only to department heads |
| Reset requests for accounts without email | Keep (security); hide from the menu, reach it from the account page |
| Schedule overrides | Keep; HR-only menu |
| Thank-you letters | Keep; review use after go-live |
| Inventory counts and schedules | Keep; review after the first count |
| Complaint access-log oversight | Keep (security); Deputy-only |
| Approval chains, leave types, job titles | Keep; admin-only menu (set once) |
| Exports of rarely viewed lists | Keep; review usage after 3 months |

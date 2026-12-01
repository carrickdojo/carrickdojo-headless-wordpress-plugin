# Dojo Club plugin: full proposal (1 Dec 2026)

**Status: complete draft for approval.** Workflow: nothing is built without an explicit yes to a specific step, one small step at a time, changes as `git apply` patches, every command with its folder and a one-line description.

**Build status (repo copy):** built and tested on the live server: settings, the live and test secrets, the `/json/dojo/v1/stadas` route, hardening, roles and permissions (without the guard rails), the audit log, the Health panel, the live/test scope, dojo years (New Year, End Year), their sessions, one-off sessions, bulk cancel and reinstate, the session read routes, session codes (made and printed once, stored only as hashes), code sign-in with tokens (`rochtain/isteach`, `amach`, `mise`) and the daily cleanup job (phase 2), then the second step for staff sign-in: authenticator-app codes and recovery codes (phase 3). See `security.md` and `data.md`. Everything else below is still design.

Tags used below: **Decided** (you said so), *Suggested* (my proposal, not yet agreed), **Open** (needs a decision).

**Related docs (kept in the Claude Project, not in this repo):**
- `registration-form-2026-27-fields.md`: the old Google form, for reference only.
- `registry-retention-policy-draft.md`: the working retention table for registry data (section 8 summarises it).
- `safeguarding-officer-brief.md`, `club-site-handoff-2026-11-29-night.md`, `refactor-handoff-2026-11-29.md`, `polls-handoff-2026-11-24.md`, `diagrams-spec-and-plan.md`: earlier work. The diagrams plan and the club site refactor are paused.

## 1. Purpose and scope

- **Decided.** One WordPress plugin, "Dojo Club", is the **only addition** to a default WordPress site. No theme, no ACF, no other plugins.
- **Decided.** It manages the whole dojo: sessions, polls, quizzes, personas, pathways and achievements, library, members, registry, messages, blog, policies, proposals, administration and finance.
- **Decided.** WordPress is headless. It is reachable only through wp-admin and the club site's server on Vercel. The club site displays and stores nothing, and passes registration data straight through without logging it.
- **Decided.** The plugin takes over the headless theme's remaining job: the contact form (as **Messages**). The theme's **pages and projects are retired.** "Projects" becomes a tag on blog posts.
- **Decided.** Irish data law applies. We collect nothing we have no requirement to collect.
- **Decided.** Other dojos run on different days, times and places, so day, time, venue, capacity and ratio are **settings**, not fixed values.
- **Decided.** We will trial many different approaches, so rules (belts, pathways, achievements) are stored as **data**, not hard-coded.
- Official repo: `carrickdojo/carrickdojo-headless-wordpress-plugin`. It was mirrored from `blobiddy/carrickdojo-polls` with full history. Plugin 0.4 is retired: `main` is now the Dojo Club rebuild, and `dev` is where work continues.

## 2. Principles

1. Children first: collect little, delete early, never link a vote to a person.
2. The plugin owns the rules (validation, timing, scoring, approvals, privacy). The front end displays.
3. Personal data lives only in **Registry**, **Members**, **Messages** and staff identities in the private audit detail. (Two small exceptions: a badge token points to a member, and the rota links to staff.)
4. Everything members write is **pending** until a mentor approves it.
5. Simple storage: no excess joins, no over-engineering.
6. Versioned API at `/dojo/v1/`, with a **live** and a **test** secret (both stored hashed).
7. Deletion is **automatic wherever possible.**
8. Tables are built to the **data and performance rules** in section 15.
9. **API route names are in Irish**, in ASCII with the fadas stripped. See section 16.

## 3. Security

- **Decided.** Every route needs the secret. There are **no public routes**, including results and policy documents. The browser only sees what the club site sends.
- **Decided.** The plugin closes the other doors: core REST routes for logged-out visitors, XML-RPC and the public front page. The plugin sets the `/json` REST prefix itself.
- *Suggested.* Personal responses are sent `private, no-store`.
- *Suggested.* Rate limits use the theme's pattern: the club site forwards the visitor's IP (`X-Client-IP`) with a shared secret that the plugin checks. Spam: honeypot field, rate limit, mentor approval. No Google reCAPTCHA.
- **Decided.** Email goes through WordPress's `wp_mail()`. The provider (Resend today) is configured at site level, and the plugin doesn't depend on it. See **Notices and email** in section 10 for the rules on what is sent.
- **Decided. Two-factor sign-in uses an authenticator-app code (TOTP)** after the password, with **recovery codes**. It applies to the **Safeguarding Officer, Champion, Webmaster and Technical Mentor.** The plugin **warns** when a person in one of those roles has no second step, but lets work continue, so we can test. Built: see `security.md`. It works with open-source apps (for example Aegis, Ente Auth, KeePassXC) and needs no outside code.
- **Decided. Passkeys (WebAuthn) are not used.** They were judged impractical for now: on Firefox on Linux they need a hardware key or a password-manager passkey, and they need an outside library. They may be added later as an extra method.
- **Decided. No QR code.** The secret is shown as text and as an `otpauth://` link. Drawing a QR code needs an outside library, which is more code to trust for little gain.
- **Decided. 8 recovery codes**, shown once, stored hashed, each usable once. Turning the second step off and making new recovery codes both need a current code.
- **Decided.** A lost phone is reset by one of those same four roles (permission `dojo_reset_second_step`), **never for yourself**, and every reset is recorded in the audit log. **Decided:** the extra safeguard (a second person confirms) **will be added later.**
- **Decided.** A **trusted device** may be remembered, for **a few days at most.** *Suggested:* 3 days, as a setting. Not built.
- **Decided.** wp-admin is entered **only at `wp-login.php`** (password plus the second step). Wasmer's magic-login link (`/wasmer/v1/magiclogin`) is **deliberately not allowed through** the REST closure: it would sign someone in without the second step. Setting a password for the administrator account is a prerequisite for installing the plugin, and the install docs say so.
- **Open.** Two-factor on hosting accounts (Wasmer, Vercel, GitHub, DNS) is coming soon, and matters more because anyone in the Wasmer account is the root of trust.
- *Suggested.* Registry data is read only in wp-admin. The public API accepts new registrations only, and never returns them.
- *Suggested.* Cloudflare notes carried over: `club.` and `cms.` are DNS only. If either is ever proxied, bypass the cache for the API and read visitor IPs from the proxy header.

## 4. People, roles and access

### Roles
- **Decided.** Champion, Safeguarding Officer, Technical Mentor, Mentor, Volunteer, Committee, and a **separate Webmaster** role (holds the keys, secrets and resets). One person can hold several roles.
- **Decided.** Mentor accounts are created by the **Champion, Safeguarding Officer or Webmaster**, from the approved registry record. (This replaces the earlier "or Technical Mentor".) The Champion or Committee approves a mentor. *Suggested:* the Webmaster sees only the name and email needed to create the account, not the rest of the record.
- **Decided.** Guard rails: only the Champion or Safeguarding Officer grants registry access and the Champion and Safeguarding Officer roles. Nobody changes their own roles.
- **Decided.** wp-login protections: lockout, strong passwords, short idle timeout. Roles removed when a mentor leaves, and optionally lapsing when vetting expires.
- **Decided.** The Webmaster can't be restricted by the plugin, so the control is the audit log, process and minimal data. *Suggested:* a hash-chained audit log, a separate admin account, and the Webmaster named in the privacy notice.
- **Decided. Ninja mentor (youth mentor).** A ninja can also hold a limited helper role. It sits **halfway between a ninja and an adult mentor.** The **Champion approves it.** They stay a ninja (the guardian's registration and consent stay as they are, no second record). They get **broad access to club functions but no personal information**: no registry, no member records, no messages.
- *Suggested.* Ninja mentors see the Tonight screen's counts and personas but **not names**. They are not counted in the mentor-to-ninja ratio, have a named supervising mentor and are never alone with ninjas. They are shown on the rota as "ninja mentor". The role could be earned through a belt or an achievement, as an option. **Open:** exactly what they can do, and any minimum (belt or age).
- **Decided (parked).** Other under-18 helpers who are not ninjas: a possible future addition. The design only needs to avoid blocking it (year of birth stored, role held as data).

### Ninja tiers and sign-in
- **Decided.** Under 13: a member record maintained by mentors, a limited view (belt, achievements, progress) and personas. Under 16: an account with parental permission. Under 18: an account allowed. Ireland's digital age of consent is 16, which a Safeguarding Officer review should confirm.
- **Decided.** Every member has a **physical badge with a QR code.** Scanning on the site during an active session signs a ninja in and **is also the check-in** (attendance, recorded in the registry). **Mentors can check in with their QR code too, but they need a password to sign in**, so a lost mentor badge cannot open member records. Session codes also still exist (member, mentor, screen), for visitors and forgotten badges.
- **Decided.** The QR holds a random revocable token, kept out of server logs (after a `#` in the address). Viewing needs only the badge, and editing a profile could need a PIN or mentor presence. A forgotten-badge member gets a one-night code from a mentor, and the mentor ticks attendance by hand. A lost or replaced badge is revoked and a new QR code is printed onsite, quickly and easily.
- **Decided.** Personas are a **separate sign-in with their own recovery code.** The server never stores which member uses which persona. The only exception is a mentor merging a persona into a member at the ninja's request (see section 6).
- **Decided.** Public access to member records is very restricted. **Mentors see all member records.** Under-13s can't edit their own record, and a mentor assigns their achievements and progress.

## 5. Data categories (15)

| # | Category | Contains | Personal data |
| --- | --- | --- | --- |
| 1 | **Sessions** | dojo years (two halves), sessions (cancelled or changed, topic), rota, the session showcase (projects) | no (rota links to staff members) |
| 2 | **Access** | session codes, sign-in tokens, badge QR tokens (hashed), staff second step (TOTP, recovery codes), lockouts | badge token points to a member |
| 3 | **Polls** | polls, questions, votes, voted, results, member-submitted polls | no |
| 4 | **Quizzes** | quiz runs, answers and points | no |
| 5 | **Personas** | persona, avatar seed, stats, belt, pathway and achievement progress assigned by mentors, recovery code (hashed) | no (by design) |
| 6 | **Library** | books, equipment and other items, copies, loans, reviews | no (persona text and avatar) |
| 7 | **Members** | preferred name, avatar, working on, projects, links, stats, belt, pathway and achievement progress, ninja mentor flag, computed flags from the registry | **yes** |
| 8 | **Registry** | ninjas, guardians (one guardian can have several ninjas), mentors (vetting, training, emergency contact), volunteer and mentor interest from guardians, consents with versions, attendance and check-ins, collection permissions and collection checks, emergency events, rights requests, policy acknowledgements, printable session sheet | **yes** |
| 9 | **Messages** | "Get in touch" messages from the website: name, subject, message, optional phone and email, consent | **yes** |
| 10 | **Blog** | posts, featured images, tags, category, pending queue | public byline if chosen |
| 11 | **Policies** | public policy documents: safeguarding, charter, technology use, privacy | no |
| 12 | **Proposals** | Markdown plus metadata, status lifecycle, voting rounds linked to polls | no |
| 13 | **Administration** | audit log, roles, approvals queue, notice settings, retention and breach records, settings (venue, contact details, capacity, ratio), test-data flags | staff identities (private detail) |
| 14 | **Finance** | annual summary (per dojo year) | no |
| 15 | **Pathways** | schemes (belts and others), levels and requirements, paths and steps (links), the public achievements list | no |

Also accepted into scope: attendance and check-in, a mentor-to-child ratio check, consent records with versions, rights-request log, collection permissions, vetting and training expiry reminders, notices to parents (via `wp_mail`), policy acknowledgements, and belts, pathways and achievements (see section 6). **Open:** breach log, committee records. (Equipment is covered by the Library. Capacity is decided, see section 6. There is no waiting list for now.)

## 6. Category notes

### Sessions (decided)
- **Dojo Year is a stored record** and follows the academic year. It has **two halves**: September to Christmas, and Christmas to summer. The number of halves is a setting, so other dojos can differ. Reports, finance summaries, the yearly registration and the rota all hang off the dojo year.
- **Club settings, held once:** weekday, start and end time, venue (name and address), contact details, capacity and ratio. Sessions, notices and the privacy notice all read from these. Any single session can override the time or venue (a changed or moved session).
- **Capacity: 50 ninjas, and 13 ninjas per mentor.** Both are settings, and **the lower of the two always applies.**
- **When full:** registration is always open unless full. When full, the registration form closes and shows a "full, please contact us" message. This is handled **by phone**, as it is today (it hasn't happened yet). **No waiting list for now.**
- *Suggested (you said OK):* registrations for the dojo year decide when the form closes. Check-ins decide the warning on the Tonight screen.
- **Setup flow (decided):** **New Year** creates the dojo year **and its sessions** in one step: name, dates, two halves and the breaks (school holidays and closures). The sessions are either every club weekday outside the breaks, or **the session dates of an earlier year**, moved forward 52 weeks. There are **no drafts**: the year and its sessions are live as soon as they exist. **End Year** archives a year once it has no future sessions left (they must be cancelled first), and can delete a year created by mistake. **One-off sessions** are added by hand on the Sessions screen.
- **Each session** has a date, times, venue, status (planned, cancelled, changed), an optional topic, a one-off flag, a rota, and its codes and check-in. A session has no public message. The scope (real or test) is its test flag.
- **Quick actions:** cancel, reinstate (one or several at once), move a date. The club site shows the sessions as a calendar, read from the API.
- **Test mode:** a flag keeps test sessions and votes out of reports.

### Rota (decided in outline, to be refined later)
- **Decided.** The rota will be refined later. The first version includes: showing who is **unavailable** as well as who is on, an **automatic warning** when a session has too few mentors for the ratio, **volunteers on the rota the same way as mentors**, and **cover requests** ("can't make it, need cover") as a feature.
- *Suggested.* Mentors can sign themselves up for sessions, and a coordinator (for example the Champion) can assign people too. Both work, and the details are for the later refinement.
- The rota feeds the ratio check and the Tonight screen's "mentors on site against the rota".

### Tonight screen (decided, details suggested)
- **Decided.** The live check-in count is a **public data point** (a number only, no names). It is shown on the session screen and on the club site. It reaches the public through the club site, so "no public routes" still holds.
- **Decided.** An **emergency button** ("fire drill / evacuate"): it shows the session sheet (who is on site and mentors' emergency contacts) and records the event (when, and which role pressed it).
- **Decided.** The **collection check is optional per child.** A parent can request it on the registration form. A child with the request shows a collection tick on Tonight at the end of the session, and a child without one doesn't. Nothing is ticked for everyone by default.
- **Decided.** Mentors can **see the session's personas** (the personas active in tonight's session).
- *Suggested.* The top bar shows date, venue, start and end session, and a live indicator. Counts: ninjas checked in against capacity, mentors and volunteers on site, the ratio against 13, and a warning if either limit is passed. Lists: checked in (name and tier, under-13s marked), expected but not here, mentors on site against the rota, and tonight's personas.
- *Suggested.* Actions: check in by hand (forgotten badge, one-night code), print the session sheet, show, rotate and print session codes, a log of failed badge scans, start a quick poll or quiz, and close session (ends the live codes and deletes tonight's tokens).
- *Suggested.* A **flagged items** panel shows the console notices (expiries, unread messages, approvals waiting) so they are assessed at each session (see Notices and email, section 10).
- Only mentors (signed in with a password), the Champion and the Safeguarding Officer see Tonight with names. Ninja mentors see it without names (section 4).

### Badge cards (decided in outline, to be extended later)
- **Decided.** Cards are printed on a **normal printer**. A mentor can **print one or many**, choosing which members, with fine-grained control.
- **Decided.** The badge card will be **extended in a future update.**
- *Suggested.* Any mentor can revoke a lost card and print a new one on the spot. Reprints and revokes are recorded in the audit log by role.

### Personas (decided)
- Made only during a valid session, from word lists held by the **front end**. The plugin checks only a persona's shape (2–4 words, allowed characters, length, not code-like). That is a known exception to "the plugin owns the rules".
- An **avatar seed** (random, 16×16 pixel art, drawn by the front end) is copied to projects, reviews and posts so the avatar survives the persona.
- **Decided.** Stats are totals (points, counts of quizzes and projects, and a plain "polls taken" count with no detail). **Pathways, belts and achievements may be assigned to a persona**, by a mentor.
- **Decided.** The merge is **purely a mentor function.** A ninja who wants the persona's activity recorded on their record (purely for running the club, for academic progress) **asks a mentor and tells them the name of the persona they used.** The mentor finds it among the session's personas and merges it into the member. The ninja starts it, the mentor does it, and nothing is matched automatically.
- **Decided.** **The persona ends after a merge.** Its sign-in stops and it is removed.
- *Suggested safeguards:* the merge is **one way and leaves no link behind.** It copies the progress to the member record. The server stores no record of which persona became which member. The audit log records only that a merge happened, by role, with no names. Projects and reviews already posted stay as plain text with the avatar.
- *Suggested.* A persona has no attendance, so session counts for a belt can't be computed. A mentor confirms them by hand on a persona, and after the merge the member's computed count applies.
- Deleted **6 months after last use**, with a "deleting soon" flag in the final month. A persona can be "marked to keep". Projects and reviews stay as plain text plus the avatar. Project links must point to the project itself, never to a profile page.
- **Open:** the recovery code details and the full persona design. We said we'd look at personas in detail after members.

### Members (decided)
Types: ninja, mentor, committee, volunteer. A ninja can also carry the **ninja mentor** flag (section 4). A member record has computed fields from the registry (one way, never written back) and editable fields (13+ can edit). It holds personal data and needs parental consent for under-16s. It also holds the member's **belt, pathway and achievement progress** (see below). **Open:** final field list.

### Pathways, belts and achievements (decided, details suggested)
- **Decided.** The current belt system is kept: eight belts (White 5 sessions, Yellow 10, Blue 15, Green 20, Orange 25, Red 30, Purple 35, Black 40 total sessions, at least 5 more since the last belt), plus set projects and skills, presentations from Yellow, mentor-approved game plans for Red and Purple, support from at least three mentors for Black, and a public ceremony. (Source: the CarrickDojo ninja advancement guidelines.)
- **Decided.** There are **pathways** (tracks of projects and tools, using Raspberry Pi project tracks plus our own custom paths linking our favourite projects and tools) and **achievements**, which are separate things. **Belts denote your level.** A member's title can combine the two, for example "blue belt web programmer".
- **Decided.** **Achievements are a core club function.** There is a **public list of achievements, and it grows over time** (so the list is data that mentors add to, not fixed in code).
- **Decided.** We will trial many approaches, so rules are data, and the solution is future-proofed now.
- *Suggested.* **Scheme:** a named, versioned set of levels (for example "Belts 2026"), each with a name, colour, order and requirements. Belts are the first scheme. Several schemes can exist, and one is active.
- *Suggested.* **Requirement types:** `sessions` (a total, or a number since the last level), `step` (a path step done), `presentation`, `plan-approved`, `mentors-agree` (a number of mentors), and `custom` (a label a mentor ticks by hand). An unknown type shows as a manual tick, so new ideas never break old data.
- *Suggested.* **Path:** one record with an ordered list of steps held inside it, like poll questions. Each step has a title, a difficulty level and a link to a project, tool or resource. **Links only**, https and allowlisted (for example projects.raspberrypi.org). Raspberry Pi content is never copied.
- *Suggested.* **Achievement:** a named award in the public list, with a short description, an optional picture (approved images only) and the date it was added. Giving one to a member or persona records the achievement, the date and the confirming mentor.
- *Suggested.* **Progress** lives on the member record, or on a persona until it is merged: scheme and version, level, step, the date confirmed, and the confirming mentor. Changing a scheme creates a new version, so earlier awards stay valid. Session counts are computed from check-ins and never stored.
- **Open:** whether paths belong to belts, are topic tracks across belts, or both. Who confirms a step (any mentor, or the ninja marks and a mentor confirms). Whether paths are public to browse. Whether the plugin tracks the belt process (applied, projects submitted, presented, mentors agreed, awarded) or only the awarded belt. Whether belt session counts are settings. The first list of achievements.

### Registry (decided and open)
- The registry itself is visible only to the **Safeguarding Officer and Champion.** Mentors see **derived views** only: member records, the Tonight screen and the printed session sheet.
- A parent or guardian registers a child through an online form on the club site. **Everyone registers again for each dojo year**, with a new notice and fresh consent, and the Google form data is deleted. Registration is always open unless full (see Sessions).
- **Decided.** **A registration is approved by the Champion or the Safeguarding Officer.** Mentors don't approve registrations, because they can't see the registry. (This replaces the earlier "a mentor approves it".) *Suggested:* a new registration shows as a flagged item in the console, so it is picked up at the next session or sooner.
- **Decided.** The registration form asks for **the main bits only.** The current Google form is much out of date, so it is a reference, not a template (see `registration-form-2026-27-fields.md`).
- **Decided.** **A parent or guardian can register several children (siblings) in one go.** The guardian's details are entered once, then each ninja is added. One guardian record links to many ninjas.
- **Decided.** **The guardian can say they would like to join as a volunteer or mentor**, as an option on the same form. It is an **interest only, a note for the Champion**: it creates no account and no role. Becoming a mentor or volunteer still goes through the normal approval (vetting, training, emergency contact, approved by the Champion or Committee), reusing the details already given.
- *Suggested.* The registry holds one **person** record per guardian, linked to each ninja. Changing the guardian's phone or email changes it for all their children.

**Registration field list (main bits only). Decided.**

| Part | Field | Notes |
| --- | --- | --- |
| Guardian (once) | Name | required |
| | Phone | required |
| | Email | required |
| | Second emergency contact (name, phone) | optional |
| | Email updates | optional, yes or no |
| | Volunteer or mentor interest | optional, a note only |
| Each ninja | Name | required |
| | **Year of birth** | required. Not an age band. The tier is worked out from it. |
| | "Is there anything we should know to keep your child safe at the dojo? For example allergies, a medical condition or extra support needed." | optional, one text box. Replaces the old medical question. **Appears on the printed session sheet** (destroyed after each session). |
| | Collection check requested | optional, yes or no (see Tonight screen) |
| Consents | Policies read, rules and acknowledgements | **placeholders only.** The wording is to be adjusted and **confirmed with the other mentors and the Safeguarding Officer** before it goes in. The plugin stores the approved wording with a version and date. |

- **Decided.** Dropped from the old form: previous experience, interests, computer experience, how they heard of us, laptop request and WhatsApp consent. (Ninjas can record their interests on their member record.)
- **Open (consent wording).** The old "child can't leave unless collected by a parent or guardian" consent sounds off, and sits badly with the optional collection check. The rule and the check need to agree. The "under 12 accompanied" rule also differs from the plugin's tiers (under 13, 16, 18) and needs reconciling.
- **Open (health data).** The safety box is health data. It needs a stated purpose, a retention rule and a legal basis in the retention policy.

**Mentor and volunteer field list. Decided.**

| Part | Field | Notes |
| --- | --- | --- |
| Person | Name, phone, email | required |
| | Role | mentor or volunteer (held as data) |
| | Emergency contact (name, phone, relationship) | required. Goes on the session sheet. |
| Vetting and training | Vetting status | none, in progress, cleared |
| | Vetting date and expiry | drive the expiry reminders |
| | Safeguarding training: date completed and expiry | |
| | No vetting reference numbers or certificates | only the status and dates are stored |
| Approval and status | Approved by (a role) and date | the Champion or Committee |
| | Active, or left, with the date | |
| | Policies acknowledged, with version and date | placeholders until the wording is confirmed |

Not stored: address, date of birth, photo, availability (the rota holds availability).

- The **session sheet** is printed before each session (who is on site, mentors' emergency contacts, each ninja's safety note) and destroyed after.
- **Open:** a fully vetted, documented retention policy is needed **before any registry code** (see section 8 and `registry-retention-policy-draft.md`).

### Messages (decided)
- **Decided.** These are the **"Get in touch" messages from the website**, in their own section, separate from the registry.
- **Decided.** The **Safeguarding Officer, Champion, Webmaster and Technical Mentor** can see and delete them. Nobody else can.
- **Decided.** Messages are **deleted automatically after 90 days.** (It is a fixed, short period because manual deletion might not be properly observed over the summer.)
- **Decided.** Form fields: **name (required)**, a **subject dropdown** with a list of subjects, a message, an **optional phone number**, an **optional email** (both optional, so a message may have neither), and a **consent checkbox.**
- **Decided.** **New-message notice, notice only:** WordPress emails the readers "You have a new Get in touch message" with a link to wp-admin. The email carries no name, subject, phone, email or message text, so personal data stays in WordPress and is deleted at 90 days. (This follows the general rules in **Notices and email**, section 10: the email is opt-in and part of the weekly digest.)
- *Suggested.* The notice goes to the four reader roles. Unread messages show on the admin dashboard, with a warning before one reaches its deletion date.
- *Suggested.* The consent checkbox must be ticked to send, and the consent wording and version are stored with the message. The form keeps the spam protections from section 3 (honeypot, rate limit).
- *Suggested (draft of 5, a setting that can change without code):* Joining the Dojo; Volunteering or becoming a mentor; Sponsorship, grants or donations; Safeguarding or privacy (including data requests); General question. **Open:** your OK on this list.

### Blog (decided)
- Members aged 13 and over can submit **blog posts, polls and quizzes** from the front end.
- Nothing is public until a mentor approves the post **and** its image in full.
- The **byline is chosen per post**: the member's preferred name, or a persona name and avatar by default. No author link is stored. The **approver is responsible**, and is recorded with the approval date.
- Featured image: the front end sanitises it. Server-side validation in the plugin may be added later, and pending images must stay unreachable.
- Optional metadata: introduction, tags, category, freshness and AI assistance (both optional).
- No comments.

### Policies and Proposals (decided)
- **Policies** are held in WordPress and read through the club site. They are the safeguarding documents, the charter, the technology use policy and the privacy policy. Each has a type, an approver, a review log and freshness, with revisions. *Suggested:* only the Safeguarding Officer's review makes a safeguarding document reviewed. **Open:** who approves the others.
- **Proposals** have their own section: Markdown with metadata, and a lifecycle of draft, comment, voting, accepted, rejected, review and withdrawn. Each voting round is a poll linked to the proposal.

### Finance (decided)
A very simple annual summary per dojo year, published openly. *Suggested:* category totals, not transactions, no donor names, approved by the Committee before it goes public.

### Library (decided)
A core club table covering **books, equipment and other items**: items, copies, loans (requested, approved, returned) and reviews, with the persona stored as text.

## 7. Polls: the simple model

**Terms.** A **poll** is the whole thing, with one or more **questions**. A poll has a **kind**: `poll`, `quiz` or `rfc`.

**Storage.**
- One WordPress record per poll (`dojo_poll`): title, intro, kind, `audience`, `session_on` (optional), `opens_at`, `closes_at`, `approval`, `test`, a `schema` number, **all questions as a list inside the record**, and the **results** written back when it closes.
- `dojo_votes`: random ID, poll, question, answer (small JSON), `session_on`. No timestamp.
- `dojo_voted`: one row per question a voter has answered. It has a generic `voter` hash, no ID and no timestamp, and is deleted when the poll closes.
- No questions table, no results table, no joins.

**Audiences (first version):** `session` (signed in tonight), `members` (any signed-in member), `public` (anyone, one vote per browser token plus rate limits, labelled "open poll, unverified"). `guardians` (single-use links) is a later addition.

**Answer formats.** **Decided.** First version: `yes-no`, `choice` (one or several), `scale`, `ranking`, `number`, `allocation`, `date`, and `choice` options with a picture. A quiz question is a `choice` question with `correct`, `seconds` and `points`. **Decided: no free-text answers**, so nothing typed by a voter is ever stored. Each format has a `type` and its own small settings inside the question, and a `schema` number lets formats be added later without changing the tables. *Suggested:* picture options use approved images only (same approval and sanitising as blog images), and `allocation` is "spread N points across the options".

**Rules.**
- A poll is locked once it opens. States (`upcoming`, `open`, `closed`) are worked out from the times, never stored.
- Open polls show totals only. With fewer than 5 votes, only the total is shown.
- Votes have a session date only, never a time, and random IDs, so order can't be recovered.
- Quiz answers store a duration (`elapsed_ms`) for the speed bonus, kept only until the day after.
- **Public polls are informal** (feedback, fun, quizzes). **Public quizzes** are self-paced, with **no leaderboard and nothing stored about the player.**
- Times are stored in UTC and shown in Dublin time. *Suggested naming:* `_at` for a date and time, `_on` for a date.

**Decided naming:** `poll`, `question`, `options`, `approval` (`pending` or `approved`), `state` and `results` for the data. The routes are in Irish (section 16): `/pobalbhreith`, `/pobalbhreith/{id}`, `/pobalbhreith/{id}/votai`, `/pobalbhreith/{id}/torthai` and `/pobalbhreith/{id}/dun`.

## 8. Retention

**Decided.** Deletion is **automatic wherever possible.** A ninja who doesn't re-register is kept for a **12-month grace period**, then deleted automatically.

| Item | Kept |
| --- | --- |
| Session codes, sign-in tokens | until the day after the session |
| Quiz runs and answers | until the day after (stat totals remain) |
| Votes and `voted` | until the poll closes |
| Messages ("Get in touch") | **90 days, then deleted automatically** (readers can also delete sooner) |
| Results, polls, showcase projects, library records | permanent. *Suggested:* a yearly mentor review |
| Achievements list, pathways, schemes | permanent (they are the club's own content) |
| Persona | 6 months after last use, unless marked to keep, or until merged into a member |
| Registry and members | **draft in `registry-retention-policy-draft.md`.** *Suggested:* guardian and ninja details to the end of the dojo year plus the 12-month grace; the safety note to the end of the dojo year only; collection checks about 30 days; volunteer or mentor interest 6 months; mentor emergency contact deleted on leaving. **Open:** consents, attendance, emergency events and mentor vetting records ("to be set", needs the Safeguarding Officer and legal guidance). |

A fully vetted, documented policy (a row per field: purpose, legal basis, who sees it, how long, how deleted) is needed **before any registry code.**

## 9. Privacy rules

1. No real names, emails or dates of birth outside the registry, members and messages. The registry holds the year of birth. Outside it, only the age band is used.
2. Votes never carry a code, account or persona, and have no timestamps.
3. Personas are never linked to members or to votes. The only exception is a mentor merging a persona into a member at the ninja's request, which is one way and keeps no record of the pairing.
4. Fewer than 5 votes: total only.
5. The registry is never public. Public access to member records is very restricted. The only public figures are the live check-in count (no names) and the public achievements list (no member data).
6. Free text is plain text, length-limited, mentor-approved. Links must be https and point to the project itself. Poll answers are never free text.
7. No tracking, analytics or third-party CAPTCHAs.
8. Secrets and tokens are stored hashed.

## 10. Administration, audit and backups

- **Audit log (decided):** readable on the club site by signed-in account holders who subscribe. Each entry has a **public summary** written from a fixed template (showing the **role**, not the person) and a **private detail** that only the Safeguarding Officer and Champion can see. A **digest** of privileged actions (counts and kinds only, nothing sensitive) goes to the Safeguarding Officer and Committee, and to any adult member who subscribes. *Suggested:* sent weekly, like the other digests.
- **Backups (decided):** separate backups per data zone. *Suggested grouping:* club content, personas, people (members, registry, badge tokens, encrypted), and administration.
- **Notices and email (decided).**
  - **Decided.** Notices and reminders (vetting and training expiry, unread messages, items awaiting approval, deleting-soon items) **show in the admin console first.** We don't want too many emails.
  - **Decided.** **Fine-grained control over emails**: each person chooses which kinds of notice they get by email, and how often.
  - **Decided.** **A digest is used wherever possible, weekly.**
  - **Decided.** **Nothing skips the digest.** Urgent items are **flagged in wp-admin**, and the flags are **assessed at each session.** No immediate emails.
  - *Suggested.* Emails are **notice only**: no names or personal data, just a link to the console. Email is off unless a person opts in.
  - *Suggested.* Notices to **parents** are sent only to guardians who ticked "email updates", and are kept to a minimum.
- **Admin menu (decided additions, grouping open).** Screens: **Tonight** (see section 6; replaces the Dashboard while a session is on), **New Year** and **End Year** (years, halves, breaks, creating and ending a year), **Sessions** (list, topic, cancel and move, one-off sessions, codes), **Rota** (who is on, unavailable, ratio warning, cover requests), **Polls**, **Quizzes**, **Proposals**, **Showcase**, **Library**, **Pathways** (schemes, paths), **Achievements** (the public list, giving awards), **Personas** (list, deleting soon, mark to keep, merge into a member), **Members** (including belt, pathway and achievement progress), **Badges** (print one or many QR cards on a normal printer, revoke, reprint), **Registry**, **Messages** (the four allowed roles only), **Notices** (the console notices, plus each person's email settings; and notices to parents and mentors), **Blog**, **Policies**, **Approvals**, **Rights and deletions** (data requests, deleting-soon items, retention actions), **Reports** (attendance, numbers by tier, annual figures for finance and grants), **Finance**, **Settings** (venue, contact details, capacity, ratio, subjects list, test mode), **Tools**, **Audit log**. Each screen shows only if the role allows. **Open:** how these are grouped into menus.

## 11. Changes to the club site

It reads sessions, polls, policies, proposals, the blog, finance, pathways, the public achievements list and the live check-in count from the API instead of `.md` files. The repo copies of the safeguarding pages, charter, polls and sessions are retired. The review, freshness and approval logic for policies moves into the plugin. The front end renders Markdown from the API at run time, and sanitises it. The "Get in touch" form posts to the plugin (through the club site, with nothing logged there). The registration form (several children per guardian, volunteer or mentor interest) does the same.

## 12. Transition

**Decided (1 Dec 2026).** A fresh slate: the only data in WordPress was test data, so there is **no import from 0.4** and nothing to migrate.

1. Plugin 0.4 has been removed and the headless theme replaced. The 0.4 code stays in git history.
2. The plugin sets the `/json` prefix itself.
3. Any leftover 0.4 tables are dropped by hand.

## 13. Build phases (working plan)

The build runs in nine phases. This is the working plan as of 1 Dec 2026: the order can change, and each phase is built in small patches that are each approved first. Status is kept in step with the code.

| # | Phase | What it covers | Status |
| --- | --- | --- | --- |
| 1 | Foundation | Settings, the live and test secrets, the `stadas` route, hardening, roles and permissions, the audit log, the Health panel, the live and test scope | **Done** |
| 2 | Sessions and access | Dojo years (New Year, End Year), sessions and one-off sessions, the session read routes, session codes, code sign-in with tokens, the daily cleanup job | **Done** |
| 3 | Staff security | The second step for wp-admin (authenticator-app codes, recovery codes). Still to build: the guard rails (section 4), wp-login protections (lockout, strong passwords, idle timeout), removing roles when a mentor leaves, and a second person confirming a reset | **In progress**: the second step is built and live-tested |
| 4 | Polls and personas | Polls (section 7), personas and their recovery codes, the merge | Not started |
| 5 | Quizzes, projector screen and showcase | Quiz runs, the projector and mentor screens, the session showcase | Not started |
| 6 | Club content | Library, pathways and achievements content, Messages | Not started |
| 7 | Registry | Registration form, guardians, mentors, consents. **Only after the retention policy and legal review** | Not started |
| 8 | Members, badges and Tonight | Members, badge cards and QR check-in, the Tonight screen, rota, belts and achievements progress | Not started |
| 9 | Publishing and records | Blog, policies, proposals, finance, breach and committee records | Not started |

Transition note: there is no import from 0.4 (section 12).

## 14. Open items

**For the Safeguarding Officer (to prepare later)**
- Consent wording, and the collection rule against the optional collection check.
- The "under 12 accompanied" rule against the tiers.
- Retention periods for consents, attendance, emergency events and mentor vetting; legal basis for each row.
- Digital age of consent (16) and the tier rules.

**Registry and people**
- How a sibling's shared guardian details are changed (suggested: once, for all).
- Ninja mentor role: exactly what they can do, and any minimum (belt or age). Whether it can be earned through a belt or achievement.
- The ninja account (13+) and its link, if any, to the registry. Members are computed from it one way.
- Members: final field list.

**Pathways, belts and achievements**
- The open questions listed in section 6.

**Personas**
- Confirm the merge safeguards (one way, no link kept, audit by role only).
- Recovery code details and the full persona design.

**Security**
- Reset safeguard: a second person confirms (never-for-yourself is built). Passkeys may be revisited as an extra method. A date after which the second step is required, instead of only a warning.

**Content and admin**
- Messages: OK on the draft list of 5 subjects.
- Who approves the charter, technology use and privacy policies.
- Breach log and committee records: in or out.
- Settings for each answer format (limits, picture rules, allocation totals).
- Admin menu grouping.
- Rota: refine later (sign-up versus assigned, details). Badge card: extend in a future update, and confirm who can revoke and reprint.
- `AGENTS.md`: the `[decide]` items and which branch becomes the main line.
- AI assistance values, and the freshness values for blog posts.

**Hosting and checks**
- Wasmer: data location, encryption at rest, and whether a data processing agreement is in place. The same checks apply to the email provider and Vercel.
- Host facts to confirm (the hosting docs do not say): MySQL or MariaDB version, whether `GET_LOCK` works (the audit log uses it), whether there is a persistent object cache, and whether real cron is available (see section 15). The **Health** panel in Dojo Club > Settings now shows the first three, and whether WP-cron is off; real cron itself still needs confirming with the host.
- Check that the live `CARRICK_FRONTEND_SECRET` is not the placeholder in the public theme repo.

## 15. Data and performance rules

**Decided (1 Dec 2026).** At club size (about 50 ninjas) the database is not the limit: WordPress start-up on each request is. These rules keep it that way and keep the privacy rules enforceable. They apply to every new table from phase 2 on.

### Indexes
- **Every table is created with its indexes**, in the same step as the table. A column that is filtered, sorted, counted or looked up gets a real column and an index. JSON columns are for display only.
- **Looking up by a hash** (a code, a sign-in token, a badge token, a recovery code) uses a **unique index** on the hash column.
- **Votes:** an index on `(poll_id, question_id)`, so a tally is one indexed read.
- **"One vote each" is enforced by the database.** `dojo_voted` has a **unique key** on `(poll_id, question_id, voter)`. The code does an `INSERT` and treats a duplicate-key error as "already voted". It never does "check, then insert": two quick requests could both pass the check.
- **One row per session date:** a unique index on the session's `session_on`, so creating sessions can be re-run safely.

### Expiry
- **Anything that expires carries a `valid_until` column** (UTC): session codes, sign-in tokens, badge tokens, one-night codes, recovery codes.
- **Every read checks `valid_until`.** An expired row is refused straight away, even if it is still in the table. Privacy never depends on a cleanup job running on time.
- **The cleanup job only tidies.** It deletes expired rows, and rows past their retention period (section 8), once a day. It must also be safe to run twice, and to skip a day.
- **Real cron.** WP-cron only runs when someone visits, and this site is quiet. Where the host offers it, a real scheduled job calls `wp-cron.php` (and WP-cron's own trigger is switched off). The cleanup job (`includes/cleanup.php`) is scheduled daily and the Health panel warns if it is overdue. **Open:** confirm the host's cron (its Jobs feature).
- **Deadlines held as dates** (the 90-day message deletion, the 6-month persona deletion) are also checked on read, so the item disappears from lists on its date.

## 16. API route names (Irish)

**Decided (1 Dec 2026).** The main routes are named in Irish, so ninjas can learn the words and the club's language shows in its code.

- **Paths only.** Only the path part of a route is Irish. JSON field names, PHP code, admin screens and docs stay English.
- **ASCII, no fadas.** A path is plain ASCII with the fadas stripped (`seisiúin` is written `seisiuin`). People who know Irish will read it correctly. The Irish word is kept in the table below.
- **Same rules as before.** Every route needs `X-Dojo-Secret`, and it is limited to the scope (live or test) of that secret.
- **Sign-in routes (decided):** `rochtain` (access) with `isteach` (sign in), `amach` (sign out) and `mise` (me). For example, `POST /dojo/v1/rochtain/isteach`.

**All other names below are proposals to be checked with an Irish speaker** (tearma.ie is the national terminology database) **before they are used.** A route is only renamed in a patch that changes its code and docs together.

| English | Route | Irish word |
| --- | --- | --- |
| access, sign in, sign out, me | `rochtain`, `isteach`, `amach`, `mise` | decided |
| status | `stadas` | stádas |
| settings | `socruithe` | socruithe |
| dojo year | `bliain` | bliain |
| sessions | `seisiuin` | seisiúin |
| codes | `coid` | cóid |
| polls | `pobalbhreith` | pobalbhreith |
| votes, results, close | `votai`, `torthai`, `dun` | vótaí, torthaí, dún |
| quizzes | to confirm (`tracht-na-gceist`) | tráth na gceist |
| personas | `pearsana` | pearsana |
| library, loans | `leabharlann`, `iasachtai` | leabharlann, iasachtaí |
| members | `baill` | baill |
| registry, registration | `clar`, `claru` | clár, clárú |
| messages | to confirm (`litir` or `teachtaireachtai`) | litir, teachtaireachtaí |
| blog, policies, proposals | `blag`, `polasaithe`, `moltai` | blag, polasaithe, moltaí |
| pathways, belts, achievements | `conairi`, `criosanna`, `eacht` | conairí, criosanna, éacht |
| finance | `airgeadas` | airgeadas |
| rota, tonight, attendance | `rota`, `anocht`, `freastal` | rota, anocht, freastal |
| audit log | `iniuchadh` | iniúchadh |

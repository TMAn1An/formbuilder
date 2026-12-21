# Changelog

## Unreleased — 2026-12-21

### Form Builder: submissions
- **Bulk download:** tick submissions (or a whole page) and *Download selected*, or *Download
  all*. Choose **Excel** or **ZIP** (the Excel file plus every uploaded image, the image cells
  pointing at the files inside the ZIP) and type a **file name**; left empty, a random name
  (`{form-slug}-{date}-{8 characters}`) is used. New route
  `POST {admin}/forms/{form}/submissions/download` and `FormSubmissionArchiveService`.
- **Rows per page:** 25 / 50 / 100 / 250 / 500 / **All**, remembered for the next visit.
- **Fixed:** the page-sized black arrow under every admin list. The lists now use the package's
  own pagination view instead of Laravel's Tailwind one, and show "Showing 1–25 of 61" with page
  numbers.
- **Submission detail page redesigned:** header card with the key facts, a clean label/answer
  layout (the odd indent on every answer is gone), links for email and phone, tags for multiple
  choices, a larger image preview with Open/Download, *No answer* for empty fields, and
  **Newer / Older** buttons to step through submissions without going back to the list.

## Unreleased — 2026-11-14

### Form Builder
- **Form ownership and sharing:** a form is now managed (edited, published, its submissions
  edited or deleted, the form deleted) only by its **creator**, its **co-owners** and **Super
  Admins** (`canArchive`); other admins can view it read-only. Each form has an **Owners** page
  where those who manage it add co-owners from existing admins or remove them. New table
  `form_owners` (additive migration) and audit events `form_owner_added` / `form_owner_removed`.
  This replaces "any admin can edit any form" and "only Super Admins delete submissions".
- **Delete a form** (forms list and builder toolbar): the form's creator or a Super Admin
  (`canArchive`). Removes the form, its fields and every submission with their images for good;
  pages embedding it are unlinked. Forms with submissions need "DELETE" typed to confirm. New audit
  event `form_deleted`.
- **Unique fields:** a new field setting *Unique: one submission per value* (Text, Email, Number,
  Phone). A value already used by an earlier submission of the form, ignoring spaces and letter
  case, is refused with a message on the field, e.g. so one student ID can submit only once.
- **Edit and delete submissions** in the admin: *Edit* corrects answers (validated, unique fields
  re-checked, recorded in `metadata.edits`); *Delete* removes a submission and its images for good
  and needs `canArchive`. New audit events `form_submission_updated` / `form_submission_deleted`.
- **Step-by-step forms show the description and banner on the first step only**; later steps
  keep the title and go straight to their questions.
- **Removing and deleting pictures:** *Remove banner* / *Remove picture from this block* now sits
  right under the picture (it only takes the picture off the form). New **Manage uploaded
  images** list deletes images from the library for good (`DELETE {admin}/media/{uuid}`), but
  never one still used by any form or page; the server says where it's used instead.
- **Easier builder for first-time form makers:**
  - With no field selected, the right panel shows a 4-step guide (add fields → edit a field →
    Settings for pages/banner/thank-you → Save draft, Preview, Publish), with a tip on splitting a
    form into pages.
  - Each tab starts with a one-line hint of what it is for.
  - A field's **Key** and **CSS class** are folded under *Advanced* (they open automatically when
    one of them has an error).
  - With "one section at a time" on and no Section yet, Settings offers **+ Add a Section at the
    top**.
- **Builder usability** (reported on the live site):
  - A field's **key now follows its label** while it is still the generated key, also after the
    first (auto)save. It stops following once you type a key yourself, and is locked once the
    field has submissions. Before, the key froze at the first autosave, a few seconds after adding
    the field.
  - **Banner image** moved from the Design tab to the **Settings** tab.
  - Each **Section** field's panel shows whether step-by-step is on and has the same switch, so
    "no Next button" is explained where sections are edited.
  - **Preview** of a draft with unsaved changes saves first, so it matches the builder; on a live
    form it warns instead of publishing the changes.
- **Banner is now its own section outside the form box**, placed above or below the form
  (`banner_position`), as wide as the form or the full page width (`banner_width`). Existing
  banners move from inside the card to a section directly above it.
- **Fixed:** adding an Image block made every save and autosave fail ("The
  fields.0.settings.media id field is required") until a picture was chosen. The picture is now
  optional; a block without one isn't shown to visitors.
- **Fixed:** the builder's error box showed a stray "null"; field flags ("Needs fixing",
  "Conditional") no longer cover the form title.
- **Step-by-step forms** (Settings → Layout → "Show one section at a time"): every Section field
  starts a step; visitors use Back / Next with a "Step 2 of 4" progress bar, and submit on the
  last step. Next checks the current step's answers, steps hidden by conditions are skipped, and
  after a server-side error the form opens on the step with the error. The whole form is still
  submitted and validated in one request; without JavaScript it shows on one page. Stored as
  `forms.settings.multi_step` (off by default). See docs/FORMS.md §Step-by-step forms.
- **Banner image** (Design tab): one picture across the top of a form, above the title, with alt
  text and an optional maximum height (wide screens crop it; phones show the whole image). Stored in
  `forms.settings` (`banner_media_id`, `banner_alt`, `banner_height`).
- **Image block** (palette → Layout & content → Image, type `image_block`): a picture anywhere
  in the form, with alt text, maximum width, alignment, rounded corners, optional link and
  show/hide conditions. Collects nothing.
- Both use the page builder's media library (`page_media`); no migration. New upload route
  `POST {admin}/forms/{form}/media` (needs permission to edit that form).
- Media uploads (forms and pages) now use the size limit the server really accepts: the package
  limit lowered to PHP's `upload_max_filesize` / `post_max_size` when those are smaller. The
  builders state that limit, and the form builder checks it before uploading.
  See docs/FORMS.md §Pictures on the form.

## 0.1.0 — 2026-10-10 (unreleased)

First release as a standalone package. The Form Builder previously lived inside the IEEE IUBAT
Student Branch website; it was extracted here unchanged in behaviour and extended.

### Form Builder
- Extracted: models, migrations (same filenames, so existing databases keep their data), services,
  policies, controllers, views, CSS/JS. Host coupling replaced by config, the `Authorizer` and
  `AuditLogger` contracts, and configurable layouts/route names.
- **Submit button sizing rebuilt** (`Styling\ButtonStyleSchema`): width auto / full / custom
  (validated `px`, `%`, `rem`, capped at 100% of the container), min width, min height,
  horizontal/vertical padding, font size/weight, text/background/hover/border colours, border
  width, radius, alignment. The real button box changes. The same schema and CSS drive the page
  Button block.
- **Image Upload field** (JPG/PNG/WebP, per-field size limit and allowed types). Validated by
  detected MIME type plus an image decode, stored privately under
  `form-builder/submissions/{form}/{submission}/`, with metadata in `form_submission_files`.
  Thumbnails show on the submission page through an admin-only route; Excel exports an
  authorized link.
- Admin list/builder: **View live** (published public forms only), **Copy public link**.
- Per-form validation error bags (`form_{id}`), so several forms on one page stay independent.

### Page Builder (new)
- `pages`, `page_blocks` (one level of nesting via `parent_id` + `slot`), `page_media`.
- Blocks: section, columns (2–4), heading, paragraph (sanitized rich text), image (upload,
  alt, width, max width, alignment, radius, link), button (shared button style), divider,
  spacer, form (reference to a form, same renderer), custom HTML (sanitized).
- Flat save payload validated in full before any write (`PageDefinitionValidator`): unique
  refs/ids, ids must belong to the page and still exist, no orphans, one nesting level, no nested
  containers, valid columns, per-type settings, embeddable forms only, custom CSS permission.
  Saves are transactional with optimistic locking.
- Public `/pages/{slug}`, admin preview, View live, Copy link, duplicate, deactivate, archive.

### Infrastructure
- Assets served by the package (`/formbuilder-assets/...`) with content-hash versions.
- Page images served via `/formbuilder-assets/media/{uuid}` (no `storage:link` required).

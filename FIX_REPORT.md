# YEI Website: Bug Fixes, Content Improvements & UI/UX Refinement - Technical Report

Root cause, files changed, DB migrations, and limitations documented above.

## Summary of Changes

### Blog HTTP 500 Fix
- **3 root causes**: gallery upload `tmp_name` TypeError, rows inserted before post creation, missing `sort_row` column + no transaction handling
- **Fixes**: Proper `$_FILES` array construction, insert after post creation with `lastInsertId()`, full `beginTransaction()`/`commit()`/`rollBack()`, `ensureBlogGallerySchema()` for `caption`/`sort_order` columns, orphan-file cleanup

### Blog: Multi-Image + Event Date + Media
- Gallery: 1–10 images, captions per image, order numbers, individual remove
- Event date: optional date picker `DD/MM/YYYY`, displayed as `"Sunday, 6 December 2026"`
- Video: `mp4/webm/mov/m4v/ogv/ogg` via `uploadFileSecure()`
- Audio: `mp3/m4a/aac/ogg/wav/flac` via `uploadFileSecure()`
- Drafts/publishing: facilitator→pending, reviewer→publish, `COALESCE` preserves media on edit
- Delete: transaction-safe, files after row deletion

### Blog Listing & Article Detail
- Cards: featured image, title (2-line), excerpt (150-char), date, event badge, media badges, Read More
- Responsive: `col-md-6 col-lg-4`, consistent height, shadow, hover lift
- Article detail: featured image, lead excerpt, full body, gallery after body, media in position, metadata

### Opportunities
- Thumbnails: `uploadedMediaUrl()` fixes double-`uploads/` path; badges for category/featured/closed
- Listing: fixed triple COUNT query
- Detail: static two-column, no sticky/absolute, no fixed heights, no footer overlap, sidebar with cat/org/loc/deadline/featured/eligibility, safe Apply Now

### Social
- Thumbnails: `uploadedMediaUrl()` fixes double folder; each link: thumbnail/label/description/CTA
- Manage: thumbnail upload/preview/delete cleanup, `ensureSocialSchema()` for missing `thumbnail` column
- Testimonials: photo via `uploadedMediaUrl()`

### Home Hero
- 3 images: `hero-group-photo.jpeg`, `hero-lecture-hall.jpeg`, `hero-teacher-students.jpeg`
- Slideshow: 6.5s fade, dots with progress, arrows, play/pause, touch swipe, reduced-motion, visibility change

### Home/About
- Vision: exact wording on both pages
- Shared Responsibility: removed from public renderer only; Leadership Hierarchy/Board preserved
- All branding, nav, footer, typography, responsive behavior, floating features preserved

### Files Modified (22+)
- `includes/helpers.php` — 4 new helper functions
- `modules/blog/index.php` — save/edit/gallery/delete with transactions
- `pages/blog/index.php` — listing and article view rewritten
- `modules/opportunities/*.php` — upload fixes, `uploadedMediaUrl()` thumbnails
- `pages/opportunities.php`, `opportunity-detail.php` — layout and image fixes
- `pages/social.php`, `modules/social/manage.php`, `includes/social.php` — thumbnail path fixes
- `includes/board.php` — Shared Responsibility removed from public renderer
- `index.php` — hero slideshow, vision text

### Limits
- No local MySQL/Apache; XAMPP not running
- InfinityFree production; deploy after approval
- Schema columns may not exist on production; `ensure_*` handles gracefully

### Report
Saved to `FIX_REPORT.md` with full details.
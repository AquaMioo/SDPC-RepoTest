---
paths:
  - app/Enums/LegalDocument.php
  - app/Enums/ProjectCategory.php
---

# Enums

## Legal documents are edited on Content Management
Since 2026-11-26, Terms of Service, Privacy Policy, Terms of Use and User Agreement replaced Platform rules and System policies. They are SiteContentKey cases whose values are the LegalDocument slugs, saved as plain text: the intro, a blank line, then for each clause a heading line followed by its body. LegalDocument::content() parses the saved row, falling back to defaultText() (intro() and sections() are now just the initial copy). /legal/{document} and the sign-up agreement dialog both read content(). Each document is required on save (max 20000 characters).

## Project categories come from ProjectCategory; old values survive an edit
Since 2026-11-29 App\Enums\ProjectCategory is the one list: SaveProjectRequest validates with Rule::in(ProjectCategory::acceptedFor($project?->category)), and ProjectController sends it as the `categories` prop to client/projects/create and edit (there is no TS CATEGORIES constant any more). The first five values are the pre-list strings word for word ("Web application" ... "Data & analytics"); never rename one, since projects.category stores the display text. acceptedFor() adds a posting's own off-list category (the demo seed's "Web system") so an edit never fails on an untouched field. Matching does not read the enum: a category's words go through SkillInference's vocabulary, so a new category needs vocabulary entries too (tests/Feature/Matching/CapstoneCategoryMatchingTest::test_every_category_but_the_plain_web_one_implies_something).

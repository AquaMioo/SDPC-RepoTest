---
paths:
  - app/Enums/LegalDocument.php
---

# Enums

## Legal documents are edited on Content Management
Since 2026-11-26, Terms of Service, Privacy Policy, Terms of Use and User Agreement replaced Platform rules and System policies. They are SiteContentKey cases whose values are the LegalDocument slugs, saved as plain text: the intro, a blank line, then for each clause a heading line followed by its body. LegalDocument::content() parses the saved row, falling back to defaultText() (intro() and sections() are now just the initial copy). /legal/{document} and the sign-up agreement dialog both read content(). Each document is required on save (max 20000 characters).

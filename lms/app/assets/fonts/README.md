# Fonts used when drawing certificates

These are fallbacks so the renderer works on any host without installed fonts.

* Poppins Bold / Regular: SIL Open Font License 1.1 (Indian Type Foundry).
* DejaVu Serif, Bold, Italic: Bitstream Vera / DejaVu licence (free to use and redistribute).

The certificates issued so far use **Playfair Display** (title, body, "from ... at") and a script face for names. When the artwork is supplied, put the real `.ttf` files in `storage/certificate-assets/fonts/` named exactly as in `db/seed/certificate_templates.json` (for example `PlayfairDisplay-Bold.ttf`, `PlayfairDisplay-Regular.ttf`, `PlayfairDisplay-Italic.ttf` and the script font as `Script.ttf`). Files there take precedence over these fallbacks, with no code change.

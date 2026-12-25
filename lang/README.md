1. Extract strings to translate using `make extract` (it calls `bin/console dev:extract` of Galette)
2. Translate on [Weblate](https://hosted.weblate.org/projects/galette/), which updates `.po` files from the `.pot` one
3. Run `make mo` to generate `.mo` files

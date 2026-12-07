# Test fixtures

- `fonts/DejaVuSans-subset.*`: a subset of DejaVu Sans (about 120 Latin
  characters) as TTF, WOFF, WOFF2, and WOFF2 with the `hmtx` transform. They
  were made with fontTools. Licence: `fonts/LICENSE-DejaVu`.
- `brotli/readme.txt`: the start of this project's README, and `brotli/*.br`
  the same text compressed with the reference Brotli encoder. The file names
  give the settings: quality, window bits and mode (0 generic, 1 text,
  2 font).
- `fonts/NotoNaskhArabic-subset.ttf`: a subset of Noto Naskh Arabic (Arabic
  letters, harakat, digits and ASCII) with all its OpenType layout features,
  made with fontTools. Licence: `fonts/LICENSE-NotoNaskhArabic` (SIL OFL 1.1).
- `unicode/BidiCharacterTest-sample.txt`: every 150th test case of the
  Unicode 16.0.0 `BidiCharacterTest.txt`, © Unicode, Inc. See
  https://www.unicode.org/terms_of_use.html for its licence.

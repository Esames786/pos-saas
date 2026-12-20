# KITCHEN-SHEET-ADDRESS-CAPS-1 — kitchen sheet ka pata hamesha bare haroof me (20 Dec 2026)

## Malik ki baat
"address in kitchen sheet should always be in capital letter" — phir: "single or bulk" (dono).

## Faisla
- Paer ki jagah wali satar (venue + pata) har kitchen sheet par **BARE haroof** me: single (preview, asli release,
  English + Urdu parcha) aur bulk. Dono ek hi partial `partials/kitchen-sheet-body.blade.php` se bante hain, is liye
  badlav ek jagah.
- Venue bhi saath: client is satar ko "address" kehta hai (5 Nov: "2 dafa address aata hai" = venue + pata), aur
  dohrao ka qaida kabhi venue chhapta hai kabhi pata — sirf pata bara karte to satar kabhi bari kabhi chhoti aati.
- **Sirf chhapai.** Booking me jo likha hai wahi rehta hai (koi data nahi badalta). `mb_strtoupper(…, 'UTF-8')`
  dohrao wale qaide ke BAAD lagta hai, is liye wo qaida jyun ka tyun. Urdu haroof par koi asar nahi.
- Quotation / booking confirmation / invoice par koi badlav nahi (malik ne kitchen sheet kaha).

## Asar (system map se)
- Tables: koi nahi. Routes: koi nahi. Migrations: koi nahi.
- Screens: Kitchen Sheet (preview + release ka parcha), Bulk Kitchen Sheets — `CateringDocumentController::kitchenSheet`,
  `kitchenSheetPreview`, `CateringBulkDocumentController::kitchenSheets`.
- PRINT-PREPARE: HTML badla → har tayyar copy ka fingerprint badla → agent pehli dafa nayi PDF banata hai (jaise 26 Nov).
- Tests: `CateringKitchenSheetPreviewMySqlTest` (7 purane asserts bare haroof par + 1 naya test chaaron raaston par),
  `CateringKitchenSheetFitTenMySqlTest` (2 asserts).

## Saboot
- Blade compile + `php -l` saaf; tests ki dono files lint saaf.
- Naya test `test_the_place_line_prints_in_capitals_on_single_and_bulk_sheets`: chhoti likhai daal kar preview en/ur,
  asli release, bulk — sab me `SAKHI HASAN LAWN` / `HOUSE 12, NORTH NAZIMABAD`, chhoti likhai kahin nahi; booking
  me likha pata nahi badla. **Sabotage:** dono `mb_strtoupper` hataye → test laal ("preview en: venue bare haroof me nahi").
- Hare: Preview 26, FitTen 3, Density 11, Language 11, VenueNameOnly 6, SendLanguage 4, PrintPrepare 12,
  ProductionPrint 4, DocumentMeta 7, DocumentPdf 7, KitchenRequirementsToggle 5.

## Wapsi
`kitchen-sheet-body.blade.php` se do `mb_strtoupper` lines hata do. Koi data nahi badalta.

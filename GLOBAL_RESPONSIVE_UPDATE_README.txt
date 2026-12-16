AVG STOCK PLUS - Global Responsive Update

Changes in this package:
- Added assets/global-responsive.css and loaded it from header.php.
- Added a small presentation-only script in footer.php to make every table in the main content horizontally swipeable. Existing scroll wrappers are reused.
- Added responsive width constraints for content, forms, grids, and media.
- Print styles keep reports/receipts printable.

No PHP business logic, database schema, billing, OCR, payment, stock, approval, or permission logic was intentionally changed.

Deployment:
1. Back up the current AVG STOCK PLUS project folder and database.
2. Upload/replace the project files from this ZIP, keeping the same folder structure.
3. Ensure assets/global-responsive.css is uploaded inside assets/.
4. Hard refresh the browser / clear cached site files.
5. Test on desktop and mobile: swipe each table left/right inside its own table area.
6. Test print/PDF reports and all important workflows.

Security note:
The source config.php contains live credentials/API secret values. This update did not alter config.php. Keep it private and rotate those credentials/secrets because they were present in the uploaded project archive.

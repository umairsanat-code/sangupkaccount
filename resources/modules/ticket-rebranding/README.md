# Ticket Rebranding

A single-page web app that replaces the previous agency's branding on airline
tickets (name, number, address, logo) with your own, and adds your notes in the
footer. It needs no database, no PHP and no server-side code.

## Deploy on cPanel

1. Log in to cPanel and open **File Manager**.
2. Open `public_html`, or a sub-folder such as `public_html/tickets`.
3. Click **Upload** and upload `ticket-rebranding-cpanel.zip`.
4. Right-click the zip, choose **Extract**, then delete the zip.
5. Visit `https://yourdomain.com/` (or `/tickets/`).

Uploading the folder contents directly works too:

```
index.html
.htaccess          (hidden file: enable "Show Hidden Files" in File Manager)
assets/
  app.css  app.js  engine.js  default-logo.js
  fonts/   img/
  vendor/  pdf.min.js  pdf.worker.min.js  pdf-lib.min.js
```

Everything is bundled locally, so the app does not depend on any external CDN.

## Built-in defaults (Planet Sangu Travels)

The app opens pre-filled with the Planet Sangu Travels name, both numbers, address, logo,
brand colour (`#100564`) and the English + Urdu instructions, so you only need
to select a ticket and download it. If you change fields and click **Save as
default**, your values replace these in that browser. **Restore original**
brings back these defaults. They are set in `FACTORY` at the top of
`assets/app.js`, and the logo is in `assets/default-logo.js`
(copy: `assets/img/fly-planet-logo.png`).

## Run locally

```
node .claude/serve.cjs
```

Then open http://localhost:8765. The `.claude` folder is for local testing
only; don't upload it to cPanel.

## Daily use

1. Fill in **Agency Name, Number (and optional Number 2), Address, Logo, Notes
   and the colours**, then
   click **Save as default** (once).
2. Click **Select Ticket** or drag a PDF onto the page. It converts
   automatically.
3. Check the preview (use **Original** to compare), then click **Download PDF**.

Defaults are saved in the browser (`localStorage`), so they are kept per
browser/computer.

## Languages

English, Spanish and Urdu can be used in every field, and they can be mixed.
Latin text (English/Spanish, including á é ñ ¿ ¡) is written as real PDF text.
Lines containing Urdu are rendered right-to-left with the bundled
**Noto Nastaliq Urdu** font (`assets/fonts`, SIL Open Font License) and
placed in the PDF as sharp, high-resolution images. In the footer, Urdu lines
are right-aligned.

## Supported ticket formats

| Format | What gets replaced |
| --- | --- |
| Agency booking portal (e.g. "Agente de viajes" layout) | Top logo, agency name, agent and e-mail/phone, replaced by a full-width branded header |
| Travelport **ViewTrip** | Blue ViewTrip banner, the agency block under "Your Reservation Code", ViewTrip print header/URL and the © Travelport line |
| Sabre **Virtually There** | "your travel details pinpointed" banner and Sabre logo |
| Amadeus / GDS text itinerary (English or Spanish) | The agency name/address/phone block at the top left (booking code, date and passenger on the right stay), and the agency's sign-off line under the itinerary (e.g. "TRAVEL EMISSION"), which becomes your agency name |
| Ticket printed from a browser or webmail (Gmail, Outlook, …) | Also the browser's print header and footer (date/time, e-mail subject and address, web address, "1/2" page count); page numbers are redrawn as "Page 1 of 2" |
| Anything else | Smart detection of agency lines (travel/tours/agency words, phone, e-mail) at the top of page 1 |

Clickable links on the replaced branding (for example the old address opening
Google Maps, or the old phone number as a `tel:` link) are removed as well.

Under **Advanced options**, *Old agency words to detect* (for example
`SANGU, PLANET TOURS, 631028871`) also replaces any other line that mentions
the old agency. Lines that also contain booking data are skipped.

## Data safety

* **Tickets never leave the user's computer.** All processing happens in the
  browser with pdf.js and pdf-lib, and nothing is uploaded to the server.
* **Flight and passenger data are not modified.** The app adds layers on top
  of the original pages: it covers the old branding and draws the new one.
  Flight and passenger text stays exactly as it was, in the same place.
* Before drawing, every area is checked against every passenger/flight text
  item and image. Any area that would touch ticket data is skipped.
* **The old branding is taken out of the file, not only covered.** Old text
  under the new branding is removed from the page (a search or copy no longer
  finds it), an old logo that is only drawn under the new branding becomes a
  blank pixel, old links are removed, and the document details (title,
  author) carry your agency name.
* If some old text cannot be removed safely (rare fonts), that ticket is
  flattened to images automatically, so nothing of the old branding is left;
  its text can then no longer be selected. Tick **Advanced → Secure output:
  flatten pages to images** to do this for every ticket.
* The screen shows only the preview and the download button; there is no
  summary of what was replaced (it would show the old agency's details).

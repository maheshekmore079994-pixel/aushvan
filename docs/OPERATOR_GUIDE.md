# AUSHVAN — Operator quick guide

*For the people at the counter. Short, in plain words. Each screen also has help text in Marathi and Hindi.*
*(A Marathi version of this page is to be written by a Marathi speaker — see KNOWN_ISSUES P3.)*

## Every morning

1. Switch on the PC (or open the app on the phone). Sign in with your name and password.
2. **Day Closing → Open day.** Count the cash in the drawer and type it. Now bills can be made.
3. Look at the home screen: red tiles need attention (stock to reorder, medicines expiring, udhar overdue).

## Making a bill (Sell)

1. Press **Sell** (or the big green button on the home screen).
2. Type the first letters of the item, or scan the pack. Press **Enter** to add it. Change the quantity with + / −
   or by typing it. For a loose sale (two tablets, 250 g) choose the small unit.
3. Medicines: the oldest batch is picked by itself. A medicine with a red **Schedule H** mark needs the doctor's
   and patient's names; the screen asks for them.
4. Press **Pay**. Cash, UPI or card; for **Udhar** choose the customer (or add them with a phone number).
5. The bill prints. **Enter** starts the next bill. WhatsApp sends the bill as a message if the customer wants it.

A wrong bill is never edited. Use **Return** (gives money or udhar back for some items) or **Cancel** (the whole bill,
same day, with a reason). On an udhar bill the customer only partly paid, a return gives back cash only up to what
they paid; the rest comes off their udhar, and the screen tells you the split before you save.

## Stock

- **Purchase → New purchase:** choose the supplier, type the lines from the supplier's bill (batch and expiry for
  medicines), press **Confirm & add to stock**. Take a photo of the bill under "Invoice photo".
- **Purchase → What to order:** items that are low or out, grouped by supplier; one press starts the purchase.
- **Stock → Stock count:** walk the shelves with the phone, type what you see; the differences are corrected in one go.
- **Expiry:** the Expiry screen lists what expires soon. Expired stock can never be sold; set it aside or return it to the supplier.
- A new price list: **Products → Price update**.

## Udhar (credit)

- **Udhar** shows who owes what. Press the customer, then **Receive payment**.
- **Remind on WhatsApp** sends a polite reminder with the balance.
- The customer's statement can be printed from the same page.

## While billing: hold, discount, photos

- **Hold** (a customer went to fetch money): press **Hold**, type the customer's name or a note. **Held bills** brings
  it back on any counter. Stock is not reserved while a bill is on hold.
- **Discount:** type the % on the line; the screen shows the most you may give ("up to 5%"). The owner sets that
  limit under Settings → Shop details; a role with "discount override" may give more, and one with "price override" may
  type a different price. No discount box means the shop allows none.
- **Photos:** a product can carry a photo (product page), a purchase the supplier's **Invoice photo / scan**, and a
  Schedule H bill the **Prescription photo** (bill page). Take them with the phone's camera; they stay on the server.

## Suppliers and expenses

- **Suppliers:** one page per supplier with the people who come (MR, sales, delivery) and their visit day; "Visiting
  today" shows on the list. **Pay supplier** records what was paid against the purchases.
- **Expenses:** tea, transport, electricity. **Expenses → Add expense**, choose the head, the amount and "what for".
  Cash expenses come out of the drawer and show in Day Closing. A wrong expense is **cancelled** with a reason, never
  deleted; it stays in the list struck out.

## Reports, exports and labels

- **Reports:** open a report, choose the dates (Today, This month, or From/To), then **Print**, **Excel**, **PDF** or
  **CSV**. On the phone the file opens in the share sheet (WhatsApp, Drive, email).
- **Barcode labels:** Stock → **Barcode Labels**. Add products, type how many stickers each, choose the sticker
  size, **Print labels**. A product without a barcode gets one with **Make barcode**. Print one page first and
  hold it against the sticker paper.
- **Import products:** Products → **Import**. Download the template, fill one row per product in Excel, save as CSV,
  **Check** (every problem is shown in words), then **Import**. All rows go in together or none.

## Settings (owner)

- **Shop details:** name, address, GST mode and number, drug licence numbers, bill footer. These print on every bill.
- **Lists:** categories, GST rates, units and drug schedules offered on the product form. Something in use can be
  renamed but not removed.
- **Doctors:** the doctors offered on the prescription step; a new one can also be saved while billing.
- **Users** and **Roles:** one user per person; see "Who may do what" below.
- **Backup:** see "Every evening". **Restore** (owner only, password and the word RESTORE) puts a backup back.

## Every evening

1. **Day Closing → Close day.** Count the drawer, type the amount; the screen shows the difference, if any.
2. If a USB stick is set up, the backup is taken by itself once a day when the stick is in. Settings → Backup shows
   when the last backup was. Keep the stick with the cash, not in the drawer.

## If something goes wrong

- **"No connection":** the server or Wi-Fi is down. The bill on the screen is kept; it will be sent when the
  connection returns. Write urgent sales in the paper bill book meanwhile.
- **The power went off while billing:** switch on, open Sell. If the bill was already saved, the screen says so; print it again.
- **A refusal in red** (for example "already expired", "selling price above MRP", "not enough stock") is the software
  protecting the shop; read it, correct the entry and try again.
- **Forgot the password:** the owner changes it under Settings → Users.
- Anything else: tell the owner; the owner can call the developer. Never try to "fix" numbers directly.

## Who may do what

The owner decides on Settings → Roles. By default a cashier bills and receives udhar; a pharmacist also keeps
medicines, prices and stock; a manager also purchases and closes the day; the owner does everything, including
backups, restore, users and settings.

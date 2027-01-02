# Novarr for Android: what's new

Newest first. Each section is `## <versionName> (<versionCode>)` from
`app/build.gradle.kts`, then a short bullet list in plain English for
readers. `make release-android` sends the section of the version it builds
with the APK (the update prompt in the app, the download page and the
"new version" email show it) and refuses to release while the section is
missing or still says "Notes to come". Start a bullet that only concerns the
owner with "Owner:": readers' emails leave it out, and a version with only
such bullets is not emailed to readers. Google Play takes at most 500
characters: when a section is longer, write a shorter text for Play in
`play/release-notes/<versionCode>.txt`.

## 1.50 (51)

- New: more filters in the Library. Tap Filters on any shelf and pick a genre. Pick several to see only the series that have them all.
- Books: also filter by fiction or non-fiction, has an audiobook, and in a series or standalone. Comics: by publisher. Web novels, manga and comics: completed or ongoing.
- Audiobooks: filter by genre, fiction or non-fiction, narrator, length and progress.
- Each choice shows as a chip. Tap it to remove it, or Clear all to remove them together.

## 1.49 (50)

- New: comic collections. Related comics, such as the seasons of one title, now share one tile on the Library's Comics shelf. Tap it to see them in reading order.
- Long-press a collection's tile to select all of its comics at once, to mark them read, set categories or download them.
- Owner: put comics in a collection on the website. Open a comic's edit page and fill in Collection and Order in collection.

## 1.48 (49)

- New: take the “Create your first category” card off Home. Switch off Suggest categories on Home in Settings › Home. It goes for your account, on the web and your other devices too.
- Don't use Want to read or Favourites? Hide either from Home in Settings › Home › Choose what Home shows: tap its eye. This now works before you have made a category too.

## 1.47 (48)

- New: Series by author. In the Books library's menu, see every author with their series and how many books of each you have. Type in the find field to jump to an author or a series.
- New: author pages. Tap an author's name in that list, on a series or on a book to see their series in the library and the other series they have written, with covers, descriptions and each book marked as in the library or not.
- Missing a book? Tap Request beside it on the author's page.
- Owner: Add puts a missing book straight on the wanted list, and Add all does it for a whole series. Books added with Add all are searched for gradually, after everyone's single requests.

## 1.46 (47)

- Fixed: the app could stay on its opening screen and never finish starting. If that happened to you, this version puts it right.
- Ready for foldable phones. Fold or unfold in the middle of a chapter, a comic or an audiobook and you stay where you were, with nothing marked as read by accident.
- Comics show two pages side by side on an unfolded phone, meeting at the fold.
- The audiobook player fits an unfolded screen. Half open on a table, the book is above the fold and the controls below.
- Open menus, Library filters and typed searches stay put when you fold, unfold or turn the phone.
- Home: "See all" now sits at the end of its row.

## 1.45 (46)

- Opening a search result or a highlight no longer marks the chapter as read. It counts once you scroll or turn a page yourself and reach the end.
- The "Continue" widget and shortcuts now pick up a chapter you half-read on another device, instead of an older audiobook.

## 1.44 (45)

- Pages that couldn't load now load by themselves when your server can be reached again; "Try again" is still there.
- The audiobook player's buttons no longer run off the bottom of a small screen: the cover makes room for them.
- Novarr opens in the Light or Dark look you chose, without a flash of the other one.
- The read-aloud and audiobook notifications show Novarr's icon.

## 1.43 (44)

- Read aloud: tap the headphones in the text reader to have a chapter read to you from where you are. The paragraph being read is marked and kept in view, it carries on into the next chapter and with the screen off, and you choose the voice and speed. It pauses for calls and unplugged headphones, and never plays over an audiobook.
- Search inside your chapters: on Home, switch the search to "In chapters", type a word or phrase and press search. In a series, open its chapter search and turn on "Search in the text". Results show the text around each match in bold; tapping one opens the chapter at that spot and leaves your reading place where it was. Needs a connection.
- Hold the Novarr icon for "Continue reading" and "Resume audiobook", and add the new "Continue" widget to your home screen: it shows the book or audiobook you used last, with its cover and where you are. It is cleared when you sign out.
- Manga and comics have a page slider: drag it to see the page number, let go to jump there. It runs right to left in right-to-left series and works in vertical scroll too.
- In landscape, manga and comics show two pages side by side. Covers and double-page scans stay on their own. You can switch this off in the reading mode menu.
- Bookmark an audiobook without a connection: it appears straight away and is sent when your server can be reached. A bookmark that hasn't been sent yet can be deleted offline too.
- "Download ePub" in a web novel's or book's menu saves it as an ePub file on your device.
- Settings › Display has an Appearance choice: follow the system, light or dark.
- My requests: "Categories" changes the categories of a request you made or joined.
- Chapter and manga downloads try again after a brief connection or server problem, and Settings › Offline can keep them to Wi-Fi only.
- When the device is out of space, downloads stop and say so instead of failing quietly.
- Listening progress that couldn't be sent is tried again, and Settings shows how many updates are waiting to sync.
- "Offline · showing saved copy" now goes away by itself as soon as your server can be reached again, and no longer flashes up while a page is still loading. Requests reloads by itself too.
- A manga page that didn't load has a "Try again" button.
- A manga page or cover that the server didn't have yet no longer stays missing once it does.
- Settings › About links to your server's privacy policy.
- Owner: a series' menu has "Open source page".

## 1.42 (43)

- Owner: Requests has a "Decided" list under To review, with everyone's requests you have approved or declined: who asked, what became of each and when, and a button to open what is in the library.

## 1.41 (42)

- Requests, and the pages of series, books, comics and audiobooks, have a "Details" line with links to the title's page on its catalogue (Comic Vine, NovelUpdates, Audible, Open Library, Hardcover and others). They open in your browser. When Novarr doesn't know the exact page, the link searches the catalogue instead.
- Audiobooks: a book you paused picks up the newest place from your other devices before it plays. Playing from a headset, the notification or the car no longer saves a place you never reached.
- A chapter or audiobook you downloaded opens within a few seconds when the server can't be reached, instead of waiting for it.
- Reading and listening progress that couldn't be sent is kept and tried again for up to a day, and one save that fails no longer holds up the rest.
- Manga: turning the phone keeps your page.
- "Clear cache" names the downloaded audiobooks it removes, and pauses a book playing from them first.

## 1.40 (41)

- Reading: "Jump to latest" now takes you to the furthest place you have read on any of your other devices, even if another device opened an older chapter since.
- The "read on another device" note only offers places further on than where you are, never an older chapter.

## 1.39 (40)

- Reading: a "Jump to latest" button in the reader's top bar takes you to the newest place you have reached on any of your devices, whenever you like.
- Your place is no longer lost when you keep reading past the "read on another device" note at the bottom of the reader.
- Progress that couldn't be sent while the server was out of reach is tried again sooner.

## 1.38 (39)

- Novarr is now a new app. Coming from the old one you stay signed in and keep your settings; books and audiobooks you downloaded need downloading again.
- After the move, the app offers to remove the old Novarr app.

## 1.36 (37)

- Owner: Match to a book says when an audiobook is no longer in the library, instead of asking you to update the server.

## 1.35 (36)

- Owner: match an audiobook to a book from the app, search by title and author, and ask for the ebook.

## 1.34 (35)

- Library: status, origin and sort are behind one Filters button that shows how many are on ("Filters · 2"), so the covers start higher. What you chose shows as chips you can tap away.
- Settings: a short list of sections (Home, Reading, Listening and so on), each on its own screen, instead of one long page.
- A series: long chapter lists have a scroll handle that shows the chapter you are at, and "Jump to where I am". Chapter search opens at the top with the keyboard. A very long title stops at three lines; tap it to see all of it.
- Comics: issues are called issues, and an issue the library does not have shows in its place in the list ("Issue 7 is not in the library").
- Reading right to left: the next and previous chapter arrows swap sides, like the pages.
- Listening: the player's two sliders are labelled "Chapter" and "Book".
- Your stats: the big numbers follow the 30 days / 90 days / 1 year switch, with the all-time figure underneath. Streaks have their own group, times read "4 h 37 min" everywhere, and listening per day is a bar chart.
- Wording: books and chapters saved on the device are "Downloaded". If you run the server, Requests and uploads speak to you as the owner.

## 1.33 (34)

- Listening: a Big button mode (the player's ⋮ menu) turns the whole screen into one play / pause button, so you can pause without looking. Nothing on it skips or seeks, and a swipe does nothing. To return to the normal player, hold "Hold to leave big button" or press Back twice; one Back or a swipe in from the edge only shows a reminder.
- Listening: one Bookmarks button, with "Add bookmark here" at the top of the list. The Listen tab's screen is titled "Listen".
- A series page: the button names where it opens ("Continue · Chapter 6"), and says "Read again" for a book you have finished.
- Library: "Upload a book" and "Select" are in the ⋮ menu, a selected cover shows a tick, and Highlights has its own icon.
- Tapping the current bottom tab again goes back to its first screen.
- Home: the eye in "Choose what Home shows" is the one control for the Favourites and Want to read rows. The two switches in Settings are gone; a row you had switched on stays on.
- Requests: a search that could not reach its sources says which ones and offers "Try again", instead of "Nothing found". Dates read the same everywhere ("3 Dec 2026").
- For the owner: a book request or an uploaded book opens on the website to be checked, and a disabled Approve says why.
- Fixed: "Offline · showing saved copy" no longer shows on a category's page while you are online, and a Want to read tile no longer says "NOT STARTED" and "STARTED" together.

## 1.32 (33)

- Requests: browse books by Fiction or Non-fiction, and by genre such as Fantasy or History.
- Audiobooks: you can now upload an audiobook saved as an .mp4 file.

## 1.31 (32)

- Reading: the foot of the page shows how far you are through the whole book, at the bottom right.

## 1.30 (31)

- Reading: search the chapter list in the reader to jump to a chapter by number or title.
- Onyx Boox: the reader's settings and highlight sheets appear at once, without a slide or a grey overlay.
- Listening: an audiobook in another language than the library's shows its language.

## 1.29 (30)

- Onyx Boox: the "Light app icon" switch is gone from Settings. The icon is light on a Boox without it, and the switch no longer changed anything there.

## 1.28 (29)

- Reading: a Chapters button in the reader's bar (or tap the title) opens the chapter list, so you can jump to another chapter without leaving the book.

## 1.27 (28)

- Books and audiobooks of a series are grouped: one tile for the series, which opens it with its books in reading order.
- A series shows what it is about, how many books it has, which ones are in the library (with their audiobooks) and which are missing, with a Request button for those.
- Reading: the clock and the page count at the foot of the page are larger, and black on e-ink.
- Onyx Boox: the light app icon now reaches the Boox's own apps screen, which kept showing the dark one.

## 1.26 (27)

- Reading: "Clock and progress" shows the time and how far through the chapter you are, at the foot of the page. It's on in e-ink mode; switch it in the reading settings.
- E-ink: "Sharper text" hardens the edges of the letters so they read crisper on e-ink screens. It's on in e-ink mode; switch it in the reading settings.
- Onyx Boox: "Book cover when asleep" (Settings, under E-ink mode) shows the cover of the book you're reading when the Boox sleeps.
- Onyx Boox: "Full refresh" in the reading settings clears the ghosts of earlier pages every 5, 10 or 20 pages.
- Onyx Boox: the app's icon is Novarr's own bars on white, to sit with the Boox's light icons. "Light app icon" in Settings (under E-ink mode) switches it back.
- A book with several audiobooks (a collection whose stories were recorded one by one) has a Listen button for each, in order.

## 1.25 (26)

- Onyx Boox: the app's icon is now white with a dark outline, like the Boox's own icons. "Light app icon" in Settings (under E-ink mode) switches it back.

## 1.24 (25)

- Reading: "Clock and progress" shows the time and how far through the chapter you are, at the foot of the page. It's on in e-ink mode; switch it in the reading settings.
- E-ink: "Sharper text" hardens the edges of the letters so they read crisper on e-ink screens. It's on in e-ink mode; switch it in the reading settings.
- Onyx Boox: "Book cover when asleep" (Settings, under E-ink mode) shows the cover of the book you're reading when the Boox sleeps.
- Onyx Boox: "Full refresh" in the reading settings clears the ghosts of earlier pages every 5, 10 or 20 pages.
- A book with several audiobooks (a collection whose stories were recorded one by one) has a Listen button for each, in order.

## 1.23 (24)

- Requests that aren't out yet sit under "Coming soon" at the top of My requests, soonest first. Novarr starts looking for each one on the day it comes out.
- Request something that isn't out yet and you're told so, with the day it's due.
- Requests that aren't out yet don't count towards your limit of pending requests.
- For the owner: requests that aren't out yet wait under "Coming soon" below the ones to review.
- Mark an audiobook as unread or finished from the player's menu, or by holding it in Continue listening or Stats' Listening now (or selecting it on the Listen tab). Marking it unread takes it out of Listening now and starts it again from the beginning; Undo puts it back.

## 1.22 (23)

- Listening without a connection now counts in full in your stats once you're back online, however long you listened.
- "Listening now" on Stats shows how far through each audiobook you are, and how long the rest takes at your speed. Tap one to carry on.
- A request for a book that isn't out yet says so, and when it's due.

## 1.21 (22)

- Ask for the audiobook of a book from Requests: choose Book, Audiobook or both before you send.
- A book that's already in your library, or already requested, can still be asked for as an audiobook. If the audiobook is here, Listen opens it.
- Audiobook requests show up in My requests, and open the player once they're ready.
- A notification that your audiobook is ready opens it.

## 1.20 (21)

- Built for Android 16, with newer versions of the libraries behind audiobook playback, images and connections.
- Asking Android Auto or the Assistant to "play <title> on Novarr" is now properly declared to the system.
- Nothing else should look different: tell us if playback, downloads or uploads misbehave.

## 1.19 (20)

- Comics and graphic novels have their own tab in your Library, next to Manga.
- Request comics too: Books · Web Novels · Manga · Comics. Type a title or an ISBN, or paste a Goodreads or Amazon link.
- Comics open in the page reader, left to right. Switch between pages and scrolling from the reader's menu.
- Download comics for offline reading, and hold one to add it to your categories, just like manga.
- Comics show up in your stats.

## 1.18 (19)

- Categories: hold any book, web novel, manga or audiobook to select it, then add it to your categories or mark it read or unread in one go.
- Your Library has a tab for each category, plus Uncategorised.
- Hold a book in Browse to request it straight into a category; it greys out once it's taken.
- Home is now a summary of your categories, with new chapters underneath. Turn Continue, Favourites and Want to read back on in Settings › Home if you miss them.
- Manage categories: create, rename, reorder and hide them.
- Your stats: streaks, chapters and hours, a year of activity and more. Find them on Home and in Settings.
- Finishing a chapter, or tapping Next chapter, now always counts it as read, so your progress and stats are right.
- The update prompt shows what's new.

## 1.17 (18)

- Released as part of 1.18.

## 1.16 (17)

- Listen to audiobooks in the car with Android Auto.
- Home now starts with your own things: Continue, Favourites and your lists.
- Mark any series as a favourite to find it quickly.
- A more compact Continue row, so more fits on the screen.

## 1.15 (16)

- Upload an audiobook from your phone, from a book's page, the Listen tab or by sharing audio files to Novarr.
- Uploads carry on in the background and pick up where they left off after a dropped connection.
- Your uploads are listed in My requests.

## 1.14 (15)

- Books in Requests: search for a book and ask for it.
- A Discover shelf with books you might like.
- Send a book to your Kindle or your email from the app.
- Ask for the audiobook of a book that has none yet.

## 1.13 (14)

- Listen to audiobooks in the app, with lock-screen and headphone controls.
- Sleep timer, playback speed, skip silence and bookmarks with notes.
- Download audiobooks to listen offline.

## 1.12 (13)

- Want to read: save series to read next, from any series page.
- A Want to read row on Home.

## 1.11 (12)

- Share to Novarr: send ePub files from any app to add them to the library.

## 1.10 (11)

- A Books shelf and section for the books in the library.

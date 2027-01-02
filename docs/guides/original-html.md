# Keeping a design's own HTML

`conversion: "original_html"` (WP-CLI: `--conversion=original_html`) imports a design as it was written instead of rebuilding it from native blocks. It is off by default. Without the option an import does exactly what it did before.

```bash
wp static-site-importer import design.zip --conversion=original_html --slug=little-mill
```

## What it makes

- **Pages.** Each section is one `core/html` block with the design's own HTML. Headings, paragraphs, lists and photos inside it are core blocks, so they can be edited in place. No block type is added.
- **A small theme.** It prints each page's own `<head>`, styles and scripts, and takes off what core adds around the blocks. It works without this plugin.
- **Header and footer** as shared template parts, and so is a menu above the content that is in no header, when several pages have it. Pages share one when its structure and words are the same and its links go to the same places. What a page marks differently, such as the class of its own link or of a header over a photo, and a short link such as `#menu` to a section of that page, is put back on that page. A page made later gets what most pages have. Where words or parts differ, the pages keep their own, and the report names them (`original_html_parts_differ`): a change to one does not reach the others.
- **Photos** used in the pages go to the Media Library. Everything else stays a file of the theme.
- **Styles and scripts** stay files, or stand in the page's head and foot. They are never in the page content, where WordPress changes characters such as `&&`.

Plugins, shortcodes and `the_content` filters work inside `<main>`. Jetpack's sharing and like buttons and related posts are left off the pages and articles the design drew, also after an edit; what is written later gets them as usual. A page made later gets the design's header, footer and styles. Header and footer links to a section of the home page, such as `#contact`, go to the home page there, and on articles, lists, searches and the not-found page.

In the editor a page looks as it does on the site, apart from what only a script shows. Photos have the size the design gives them, not the one core writes on them. For someone signed in, WordPress's toolbar stands above a header the design places at the top of the window (`toolbar.js`); visitors do not get that file.

## Articles

An article of the design becomes a post. It keeps its HTML and looks the same; only its place in WordPress differs.

- A page counts as an article when the site's RSS or Atom feed lists it (the feed is read but not published), when its structured data calls it one (`BlogPosting`, `Article`, `NewsArticle`), or when its structure shows it: one main heading, one date, enough text to read, an `article` or `time` element, and a list that gives the same dates for it and for pages like it, newest first. Names of sections, folders and pages are never used.
- Everything else stays a page, and so does what is not clear: a page that gives a price, a time of day, several dates or a booking form, or whose list starts with the oldest. The report says why (`original_html_article_unclear`). It also names pages that look like articles but give a date that cannot be read for certain, such as 04/03/2026 or one without a year (`original_html_articles_undated`).
- The post gets the design's date. Categories and tags come from the feed, structured data, `rel="category"` and `rel="tag"` links, the buttons the design's list is filtered by, or labels beside the dates that group the articles. An author's name stays in the page and is reported (`original_html_article_author`); no user is made.
- Its address follows the site's permalinks, and every link of the design, also those in its scripts, goes there. With permalinks that hold a post's number, category or author, or a date still to come, the article stays a page (`static_site_importer_original_html_article_kept_as_page`).
- The design's list of articles stays as it was written. A post made later is not added to it. The report names the pages that have such a list (`original_html_article_lists_fixed`).

## What WordPress knows about a page

- **Title.** The page's title without the site's name. The browser's title stays the design's until someone renames the page.
- **Description.** The design's, stored in the field Jetpack's SEO tools use (`advanced_seo_description`), and as the excerpt when no other page has the same. The theme prints one description: the stored one, or the one an SEO plugin prints.
- **Site icon.** The design's icon when it is a GIF, ICO, JPEG, PNG or WebP. WordPress takes no SVG here, so the theme alone prints that (`static_site_importer_original_html_icon_only_in_theme`). An icon the owner chose stays and replaces the design's.
- **Alternative text** of photos in the Media Library, where the design describes a photo in one way only.
- **Language.** Each page prints the design's `lang`. The site gets the language of the home page unless the owner has chosen one. When WordPress has no translation for it, or it cannot be installed, the site keeps its language and the report says so (`site_language_pack_unavailable`).

## Forms

A form that sends the site's owner something is marked `data-send="wordpress"`. Only its HTML and script decide, in any language: it asks for an email address or phone number, or for a name (`autocomplete`) and has room to write, or it was written to go by email. With Jetpack Forms active, the theme sends it: the message is stored, and mailed to the site's administration address, as it is when the form is sent. The form keeps its HTML, and its fields are read from that HTML each time, so changing the form changes what is sent. Visitors are thanked in the language of the page if that is Spanish, French, German, Italian, Portuguese or Dutch (`data-sent`), otherwise in English.

- `data-sent="We will call you."` sets the words shown afterwards.
- Some designs first show visitors what they wrote, with buttons to copy it or go back. That still happens, and the theme adds a "Send message" button there with the classes of the form's own (`data-send-step="review"`, reported as `original_html_form_sent_from_review`). `data-send-label="Send my request"` changes its words. Without `data-send-step` the message goes at the first press. If nothing to use appears on the page, it also goes at that press.
- Anything else the design shows after sending is left out, and a thank-you stands instead (`original_html_form_own_ending_left_out`).
- What became of the message, sent or refused, is shown in the form's own `role="status"` element. If that is missing or cannot be seen, the words go at the end of the form. They stay there until the visitor uses the form again, also when the design's script writes in the same place. When the form is in a pop-up, tab or menu that is closed now, the words are shown over the page. A message Jetpack refuses without a reason is said to be refused.
- The importer installs Jetpack when a form needs it, unless `materialize_dependencies` is off or `allow_missing_jetpack` is set. Without Jetpack the report says so (`static_site_importer_original_html_forms_not_connected`).
- While Jetpack Forms cannot receive a form, also when it was switched off later, the form looks as the design made it. Whoever sends it reads that the message was not sent, in the place where a thank-you would be, and the design's script does not hear of it. A form with a `mailto:` address still opens the visitor's mail app then. One that only its script sends by email says that the message was not sent.
- A form that asks for a file, a password, a card or a sign-in, or that goes to another site, is not connected, also when someone marks it by hand. The report names those with a password, card or sign-in (`private`) or a file.
- Nothing a visitor sends is dropped. Hidden and read-only fields are fields like any other. What the form's HTML does not have, such as a row or a second value the design's script added, arrives together in one field, "Other details". A password, sign-in or card field the script added is named there without its value, and so is one sent in a way that does not say what it is.
- A message is not stored or mailed when one of its fields holds only a card number, and the visitor is told why. A card number is recognised by its length, its first digits and its check digit, with or without spaces and dashes. It is not recognised inside a longer text or when it is written with dots, and neither is a security code in a field that a script adds.
- A form whose answers would not arrive is left alone and reported (`field_not_received`): one with something to fill in that a browser does not send, such as choices made of buttons, or with a hidden or read-only field and a script that fills something in when the form is sent. A field that only the design's styles hide, and that its script fills in at that moment, is not recognised: check such a form.
- The design's script cannot stop the sending, neither when the form is sent nor when its button is clicked.
- A field without a name gets one (`field-2`), and several fields with the same name arrive as one answer.
- A form made to go to a server of the design's own, such as `/api/subscribe`, is received by WordPress instead, and the report says so (`original_html_form_server_missing`).
- A form that asks for no email address or phone number is reported when it is connected, as nobody can be answered (`original_html_form_without_reply`).
- Every other form stays with the design's script: a basket or calculator, but also a message that gives no such sign. The report names it with the reason (`original_html_form_left_alone`). To have WordPress receive it, add `data-send="wordpress"` to its `<form>` tag in the page, and to go back, take it off.
- A form whose only button is `type="button"` sends nothing by itself, so it is left alone too (`no_send_button`). Fields for an email address or a phone number with a button but without a `<form>` around them are reported (`original_html_fields_without_form`).
- A required field the design hides or switches off does not stop a message. One the visitor can see and use does. A form with `novalidate` keeps it, and WordPress checks the required fields when the message arrives.
- The form is sent to the address being shown, also on a list of articles or in a search.

Many designs say near the button that nothing is sent, which is not true once the form is connected. The import changes no words. The report gives the short texts in the form and right beside it, word for word (`original_html_form_notice_to_check`, in `texts`), so that someone can read and change them. Words a script writes are not among them.

## Open points

Where the import could not be sure, it takes the careful way and says so. A row of the report's `diagnostics` with `advice` is such a point: `code` says what kind, `source_path` and `selector` where, `excerpt` the first words of the form, `message` what was done, and `advice` what to do about it. They are forms left alone, fields without a form, words near connected forms, headers and footers that differ between pages, pages that became posts by their structure alone (`original_html_articles_by_structure`) or stayed pages while they look somewhat like an article (`original_html_article_unclear`, `original_html_articles_undated`), and pages with almost nothing in their HTML because a script draws them in the browser (`original_html_page_drawn_by_script`): in those there is nothing to edit.

## Blocks' settings

Anyone who may write a post can write the settings of its blocks, and WordPress does not filter those. From them the theme prints only attributes that WordPress allows in a post, and `data-*`, `aria-*`, `srcset`, `sizes`, `loading`, `decoding`, `fetchpriority`, `tabindex` and plain styles. An element of the design with any other attribute, such as `onclick`, stays HTML.

## Pages with a password

Until the password is given, visitors see the shared header and footer, the design's styles and the password form. Nothing else of the page is printed: no sections, scripts, description or page title of the design. The design's own files, such as its photos and script files, can still be opened at their address. The same holds where another page borrows from one that is not public: a page made later or a page not found takes its surroundings from the home page, without what that page says about itself to search engines and when it is shared, and while that is a draft, private or locked they get its looks only. In the editor only someone who may edit a page gets its surroundings whole.

## Scripts

This mode keeps the design's scripts, which the [client script policy](../architecture/client-script-policy.md) otherwise removes. A script of the design runs on the site as a script of the theme does. For that reason only a user with `unfiltered_html` can use the mode, over REST too.

## When it cannot be used

The import then does the normal conversion and says why with a `static_site_importer_original_html_unavailable` warning. That happens for `url` and `figma` sources, `operation: "plan"`, the existing-theme destination, the classic theme, page choices, a user without `unfiltered_html`, and a Blocks Engine without `OriginalHtmlSite`.

## Importing again

Without `overwrite` nothing the owner changed is touched: where an earlier import is there, also when only its pages are left, the import stops before anything is written (`static_site_importer_original_html_theme_exists`, `static_site_importer_original_html_pages_exist`). With `overwrite` the pages, photos and theme of that import are replaced, **with every change the owner made in those pages**. So whoever passes it should ask the owner first. Untouched sample pages of a new site can always be replaced.

An import that was cut off half-way can be repeated with `overwrite`. Until an import is finished, a new site keeps counting as new. The same pages and photos are updated. That includes a theme the normal conversion made: its own pages are taken over and keep their ids, dates and authors. A protected page, an address that belongs to another page or post, or a post with the name of an imported article, stops the import before anything is written.

Files the earlier import wrote and the new design does not have are removed. Files the owner added to the theme stay, and so does a header or footer changed in the Site Editor, which is reported (`static_site_importer_original_html_part_kept`). If the new design has a file at the same place, the import stops before anything is written and names it (`static_site_importer_original_html_file_not_ours`). A page keeps the status it has, so one the owner made private or a draft stays that, unless the request gives a `post_status`. A page the new design has no more stays too and is reported (`static_site_importer_original_html_page_left`); with `stale_page_action: "draft"` it becomes a draft.

An import that fails part-way has its pages, posts and theme put back, and can be tried again. A plugin it installed or switched on, such as Jetpack, may stay.

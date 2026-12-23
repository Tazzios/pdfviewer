V1.6.3 November 2026  
New: pdfimage size follows width=, page=1-2,5 shows more pages with previous/next buttons (at most 10), images are loaded when shown with signed urls and the popup is as large as the popup size (default 100% = as large as the screen allows; a number stays a maximum), the page fits in the popup without scrolling, pdf.js viewers outside the screen and in a closed popup are loaded when needed (iframe loading=lazy, popup on opening), page buttons above, below or above and below the image: setting and navposition, loading indicator while a page loads, option to show the page number of the pdf instead of "Page 2 of 3": setting and pagenumber=count or pdfpage, the editor button has these pdfimage options and a searchable list of the jDownloads PDF files, pdfimage also works with file= for pdf files on the own site  #60
Change: added PHP CS Fixer (PSR-12) with composer cs-check/cs-fix and a GitHub workflow #64  
Fix: editor button dialog looked broken in the frontend with site templates that do not style Joomla dialogs (e.g. Gantry) #56  
Fix: editor button dialog in the frontend had empty space below the form and a scrollbar #57  
Change: content plugin rebuilt as a Joomla 5/6 plugin (namespace, service provider, event subscriber) #57  
Change: all texts of both plugins are in language files (en-GB), so they can be translated #57  
Change: removed leftover Joomla 4 code and deprecated database calls (getQuery(true), CMSObject) #57  

V1.6.2 November 2026  
Fix: pdfimage embed image was stretched to the full width in 1.6.1, it keeps the page proportions again #52  

V1.6.1 November 2026  
New: content plugin and editor button are now installed together as one package (pkg_pdfviewer) #50  
New: editor button rebuilt for Joomla 5 and 6, with its own default settings #47  
Security: url parameters (search, nameddest, zoom, pagemode, phrase, highlight) could inject HTML/JavaScript into the page #46  
Security: jdownloadsid is now always an integer (SQL query for pdfimage) #46  
Fix: nameddest url parameter was missing #nameddest= #46  
Fix: popups on one page could get the same id #46  
Improved: linktext, width and height are escaped #46  
Improved: pdfimage shows a clear message when Imagick is missing and no longer shows server paths to visitors #46  
Update: PDFjs to 6.5.438 #49  

V1.6.0 September 2026  
New: Joomla 6 compatible  
Update: PDFjs to 6.3.289  
Fix: Filelink did not work by @ptouw #44  
Improved: space, (, +, and ) are now possible #14  

V1.4.1 october 2025
Long overdue

Content plugin 
Update: PDFjs to5.4.149
Improved: do not place paragraph arounf textlink #37
Improved: code

V1.4.0 march 2024

New: Joomla 5 compatible #34

V1.3.2 september 2023  
  
Content plugin  
Fixed: PDFimage viewer did not work for jdownloads files #30 
Fixed: search in popup only worked for pagenumber  
Update: PDFjs to 3.11.174  
  
V1.3.1 april 2023  
  
Content plugin  
Fixed: Popup #25  
Fixed: PDFimage viewer #26  
  
V1.3.0 april 2023  
A lot of code it rewritten to add the additional parameters. Thats why there is a beta release first.
  
New: additional parameters (zoom ,pagemode, Search as phrase, nameddest)  
Update: PDFjs to v3.5.141  

editor button  
New: additional parameters
New: default option.  
  
V1.2.6 febrauri 2023  
PDFjs has now some mark and comments options.  
  
Content plugin  
Update: PDFjs to v3.3.122  

editor button  
No changes  

V1.2.5 agustus 2022  
Content plugin  
Update: PDFjs to v2.15.349

V1.2.5 oct 2021  
editor button  
Fix: Check if jdownloads is installed #13  
Improved: set default a checked radio option by default.  
  
V1.2.4  
editor button  
Fix: linktext is not shown when popup is chosen. #12  
New: default values in the config.(save it once after upgrade)  
Improved: filename as default linktext.  #11  

Content plugin    
New: url parameters for page. #10  
New: url parameters for search. #10
Update: PDFjs to 2.10.337   
  
V1.2.0  
New: We have an editor button!  
Improved: check if jdownloads exist.  
Improved: get the file path from jdownloads from other parameter.  
  
V1.1.1  
Fix: long filenames in jDownloads do not work #6  
Improved: small codes changes.
Update: PDFjs to 2.9.359
  
V1.1.0  
New: PDFjs override [TEMPLATE]/html/plg_content_pdfviewer/assets/pdfjs/web/viewer.html  
New: Show one page as an image!  
  
V1.0.0  
Fix: The 'file' tag option was not working.  
Update: PDFJS to 2.8.335  
Improved: removed open file and bookmark buttons from the pdfviewer  
Improved: allow spaces between { and pdfviewer  
Improved: Open files from other domains  
  
v0.9.0    
Fix: extension check for private files did not work. You need to put in the filename tag for this in hte jdownloads template.  
  
v0.8.0 first public release    
PDFJS version:  prerelease v2.7.570  

/**
 * Dialog of the pdfviewer editor button (Joomla 4, 5 and 6).
 *
 * @copyright  (C) 2023 Tazzios
 * @license    GNU General Public License version 3 or later
 */
(function (root) {
  'use strict';

  /**
   * Text for a quoted tag value: no quotes or braces, and no commas or "="
   * because the content plugin uses those to split the parameters.
   */
  function quoted(value) {
    return '"' + String(value).replace(/["{}]/g, '').replace(/[,=]/g, ' ').replace(/\s+/g, ' ').trim() + '"';
  }

  function size(value) {
    var v = String(value || '').trim();
    return /^\d+(\.\d+)?(px|%)?$/.test(v) ? v : '';
  }

  /**
   * Pages for pdfimage: a page or a list such as 1-2,5. Anything else is left out.
   */
  function pageList(value) {
    var v = String(value || '').replace(/\s+/g, '');
    return /^\d+(-\d+)?([,;]\d+(-\d+)?)*$/.test(v) ? v.replace(/;/g, ',') : '';
  }

  var BUILTIN = {
    viewer: 'pdfjs',
    style: 'embed',
    sizes: { embed: { width: '100%', height: '800' }, popup: { width: '100%', height: '100%' } },
  };

  /**
   * Fills missing settings so buildTag always has the content plugin settings.
   */
  function normalise(settings) {
    var s = settings || {};
    return { content: s.content || BUILTIN, copyDefaults: !!s.copyDefaults, siteUrl: s.siteUrl || '' };
  }

  /**
   * The chosen viewer. A link is shown with pdf.js, unless pdfimage is chosen for a file on this site.
   */
  function viewerFor(v, s) {
    if (v.source !== 'jdownloads') {
      return v.viewer === 'pdfimage' && !isExternal(v.file, s.siteUrl) ? 'pdfimage' : 'pdfjs';
    }
    return v.viewer === 'default' ? s.content.viewer : v.viewer;
  }

  /**
   * A full address, unless it starts with the address of this site: the plugin accepts that.
   */
  function isExternal(file, siteUrl) {
    var f = String(file || '').trim();
    if (siteUrl && f.toLowerCase().indexOf(siteUrl.toLowerCase()) === 0) {
      return false;
    }
    return /^([a-z][a-z0-9+.-]*:|\/\/)/i.test(f);
  }

  /**
   * Every word of the search text must be in the text of the file (title, category, date, file name).
   */
  function matches(text, search) {
    var t = String(text).toLowerCase();
    return String(search).toLowerCase().split(/\s+/).every(function (word) { return t.indexOf(word) !== -1; });
  }

  /**
   * Builds the {pdfviewer ...} tag.
   *
   * "default" in the form means the content plugin setting. A parameter is
   * only written to the tag when it differs from that setting, because that is
   * what the content plugin uses when it is left out. A viewer or style chosen
   * in the form is always written. With settings.copyDefaults the content plugin
   * settings that apply are written too, so later changes of those settings do
   * not change the article.
   *
   * @param {object} v         Form values: source, jdownloadsid, file, viewer, style,
   *                           width, height, linktext, search, phrase, page, navposition,
   *                           pagenumber, zoom, pagemode
   * @param {object} settings  { content: {...} } with viewer, style and
   *                           sizes.embed/popup.width/height
   * @return {string}
   */
  function buildTag(v, settings) {
    var s = normalise(settings);
    var parts = [];
    var isJd = v.source === 'jdownloads';

    if (isJd) {
      parts.push('jdownloadsid=' + (parseInt(v.jdownloadsid, 10) || 0));
    } else {
      parts.push('file=' + String(v.file || '').trim().replace(/[\s"{}]/g, function (c) {
        return c === ' ' ? '%20' : encodeURIComponent(c);
      }));
    }

    var viewer = viewerFor(v, s);
    if (s.copyDefaults || v.viewer !== 'default' || viewer !== s.content.viewer) {
      parts.push('viewer=' + viewer);
    }

    var style = v.style === 'default' ? s.content.style : v.style;
    if (s.copyDefaults || v.style !== 'default') {
      parts.push('style=' + style);
    }

    if (style !== 'new') {
      ['height', 'width'].forEach(function (dimension) {
        var value = size(v[dimension]);
        if (s.copyDefaults) {
          value = value || size(s.content.sizes[style][dimension]);
        } else if (value === s.content.sizes[style][dimension]) {
          value = '';
        }
        if (value) {
          parts.push(dimension + '=' + value);
        }
      });
    }

    var linktext = String(v.linktext || '').trim();
    if (linktext === '' && s.copyDefaults) {
      linktext = String(s.content.linktext || '').trim();
    }
    if (style !== 'embed' && linktext !== '') {
      parts.push('linktext=' + quoted(linktext));
    }

    var search = viewer === 'pdfjs' ? String(v.search || '').trim() : '';
    var page = parseInt(v.page, 10);

    if (search !== '') {
      parts.push('search=' + quoted(search));
      if (v.phrase) {
        parts.push('phrase=true');
      }
    } else if (viewer === 'pdfimage') {
      var list = pageList(v.page);
      if (list !== '' && list !== '0') {
        parts.push('page=' + (/[,-]/.test(list) ? '"' + list + '"' : list));
      }
      // Buttons and page numbers only exist with more than one page
      if (/[,-]/.test(list)) {
        ['navposition', 'pagenumber'].forEach(function (name) {
          var value = v[name] && v[name] !== 'default' ? v[name] : (s.copyDefaults && s.content[name]);
          if (value) {
            parts.push(name + '=' + value);
          }
        });
      }
    } else if (page > 0) {
      parts.push('page=' + page);
    }

    if (viewer === 'pdfjs') {
      if (v.zoom && v.zoom !== 'default') {
        parts.push('zoom=' + v.zoom);
      }
      if (v.pagemode && v.pagemode !== 'default') {
        parts.push('pagemode=' + v.pagemode);
      }
    }

    return '{pdfviewer ' + parts.join(' ') + '}';
  }

  /**
   * Puts the tag in the editor of the parent window and closes the modal.
   */
  function insertInEditor(parent, editorId, tag) {
    if (parent.JoomlaEditor && typeof parent.JoomlaEditor.get === 'function' && parent.JoomlaEditor.get(editorId)) {
      parent.JoomlaEditor.get(editorId).replaceSelection(tag);
    } else if (parent.Joomla && parent.Joomla.editors && parent.Joomla.editors.instances
      && parent.Joomla.editors.instances[editorId]) {
      parent.Joomla.editors.instances[editorId].replaceSelection(tag);
    } else if (typeof parent.jInsertEditorText === 'function') {
      parent.jInsertEditorText(tag, editorId);
    }

    if (parent.Joomla && parent.Joomla.Modal && typeof parent.Joomla.Modal.getCurrent === 'function'
      && parent.Joomla.Modal.getCurrent()) {
      parent.Joomla.Modal.getCurrent().close();
    } else if (typeof parent.jModalClose === 'function') {
      parent.jModalClose();
    }
  }

  /**
   * Makes the modal around this iframe just as high as the form, at most 96%
   * of the window. Joomla 5/6 size the <dialog>, Joomla 4 the .modal-body.
   */
  function fitToContent(win, doc) {
    try {
      var frame = win.frameElement;
      var form = doc.querySelector('.container-popup');
      if (!frame || !form || !frame.closest) {
        return;
      }

      var box = frame.closest('dialog') || frame.closest('.modal-body');
      if (!box) {
        return;
      }

      // With "reduced motion" templates such as Atum give every change a tiny transition:
      // the new height is then not there yet when it is read back below
      if (box.style.setProperty) {
        box.style.setProperty('transition', 'none', 'important');
      }

      var chrome = box.getBoundingClientRect().height - frame.getBoundingClientRect().height;
      var content = form.getBoundingClientRect().bottom + win.pageYOffset;
      var max = Math.floor(win.parent.innerHeight * 0.96);
      var height = Math.min(max, Math.ceil(content + chrome));

      box.style.height = height + 'px';

      // Anything the template adds below the form: grow instead of scroll
      var overflow = doc.documentElement.scrollHeight - doc.documentElement.clientHeight;
      if (overflow > 0 && height < max) {
        box.style.height = Math.min(max, height + overflow) + 'px';
      }
    } catch (e) {
      // Not allowed to reach the parent window: keep the size Joomla gave the modal
    }
  }

  function initDialog(doc) {
    var form = doc.getElementById('pdfviewer-form');
    if (!form) {
      return;
    }

    var $ = function (id) { return doc.getElementById('pdfviewer-' + id); };
    var val = function (id) { return $(id) ? $(id).value : ''; };
    var show = function (id, visible) { if ($(id)) { $(id).hidden = !visible; } };
    var settings;
    try {
      settings = normalise(JSON.parse(form.dataset.settings || '{}'));
    } catch (e) {
      settings = normalise(null);
    }
    var paths = root && root.Joomla && root.Joomla.getOptions ? root.Joomla.getOptions('system.paths') : null;
    settings.siteUrl = (paths && paths.rootFull) || '';
    var lastTitle = '';
    var defaultOption = $('viewer') ? $('viewer').querySelector('option[value="default"]') : null;
    var imageOption = $('viewer') ? $('viewer').querySelector('option[value="pdfimage"]') : null;
    var defaultText = defaultOption ? defaultOption.textContent : '';

    // pdfimage only works for files on this site; "default" names the viewer that will be used
    function updateViewerOptions() {
      var v = values();
      var isFile = v.source !== 'jdownloads';
      var external = isFile && isExternal(v.file, settings.siteUrl);
      if (imageOption) {
        imageOption.disabled = external;
        if (external && v.viewer === 'pdfimage') {
          $('viewer').value = 'default';
        }
      }
      if (defaultOption) {
        defaultOption.textContent = defaultText.replace(settings.content.viewer, isFile ? 'pdfjs' : settings.content.viewer);
      }
    }

    function selectedFile() {
      return form.querySelector('input[name="jdownloadsid"]:checked');
    }

    // Hides the files that do not match; the selection moves to the first file that is left
    function filterFiles() {
      var first = null;
      var selectedVisible = false;
      form.querySelectorAll('.pdfviewer-xtd-file').forEach(function (item) {
        var radio = item.querySelector('input');
        item.hidden = !matches(item.textContent, val('jdsearch'));
        if (!item.hidden) {
          first = first || radio;
          selectedVisible = selectedVisible || radio.checked;
        }
      });
      if (first && !selectedVisible) {
        first.checked = true;
      }
      show('jdempty', !first);
      refresh();
    }

    function values() {
      return {
        source: $('source-jd') && $('source-jd').checked ? 'jdownloads' : 'file',
        jdownloadsid: selectedFile() ? selectedFile().value : '',
        file: val('file'),
        viewer: val('viewer'),
        style: val('style'),
        width: val('width'),
        height: val('height'),
        linktext: val('linktext'),
        search: val('search'),
        phrase: $('phrase').checked,
        page: val('page'),
        navposition: val('navposition'),
        pagenumber: val('pagenumber'),
        zoom: val('zoom'),
        pagemode: val('pagemode'),
      };
    }

    function refresh() {
      updateViewerOptions();
      var v = values();
      var isJd = v.source === 'jdownloads';
      var viewer = viewerFor(v, settings);
      var style = v.style === 'default' ? settings.content.style : v.style;

      // Show the default size of this style as placeholder
      if (style !== 'new') {
        $('width').placeholder = settings.content.sizes[style].width;
        $('height').placeholder = settings.content.sizes[style].height;
      }

      // Use the jDownloads title as link text, unless the user typed one
      if (isJd && $('jdownloadsid')) {
        var title = selectedFile() ? selectedFile().dataset.title : '';
        if ($('linktext').value === '' || $('linktext').value === lastTitle) {
          $('linktext').value = title;
        }
        lastTitle = title;
      } else if (lastTitle !== '' && $('linktext').value === lastTitle) {
        // Do not keep the jDownloads title as link text for a PDF link
        $('linktext').value = '';
        lastTitle = '';
      }

      show('jd-group', isJd);
      show('file-group', !isJd);
      show('size-group', style !== 'new');
      show('linktext-group', style !== 'embed');
      show('search-group', viewer === 'pdfjs');
      show('phrase-group', v.search.trim() !== '');
      show('page-group', viewer !== 'pdfjs' || v.search.trim() === '');
      show('pdfjs-group', viewer === 'pdfjs');
      show('pdfimage-group', viewer === 'pdfimage' && /[,-]/.test(pageList(v.page)));
      show('page-hint', viewer === 'pdfimage');

      $('preview').textContent = buildTag(values(), settings);
      fitToContent(root, doc);
    }

    if ($('jdsearch')) {
      $('jdsearch').addEventListener('input', filterFiles);
      // Enter in the search field must not insert the tag yet
      $('jdsearch').addEventListener('keydown', function (event) {
        if (event.key === 'Enter') {
          event.preventDefault();
        }
      });
    }

    form.addEventListener('input', refresh);
    form.addEventListener('change', refresh);
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      var v = values();
      if (v.source === 'file' && v.file.trim() === '') {
        $('file').focus();
        return;
      }
      insertInEditor(root.parent || root, form.dataset.editor, buildTag(v, settings));
    });

    refresh();

    // Measure again when images, late styles and web fonts are in
    var fit = function () { fitToContent(root, doc); };
    root.addEventListener('load', fit);
    if (doc.fonts && doc.fonts.ready) {
      doc.fonts.ready.then(fit);
    }
  }

  var api = { buildTag: buildTag, matches: matches, insertInEditor: insertInEditor, initDialog: initDialog, fitToContent: fitToContent };

  if (typeof module === 'object' && module.exports) {
    module.exports = api;
  }

  if (root && root.document) {
    root.PdfviewerButton = api;
    if (root.document.readyState === 'loading') {
      root.document.addEventListener('DOMContentLoaded', function () { initDialog(root.document); });
    } else {
      initDialog(root.document);
    }
  }
}(typeof window !== 'undefined' ? window : null));

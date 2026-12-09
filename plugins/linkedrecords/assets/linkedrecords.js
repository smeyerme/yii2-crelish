/**
 * linkedRecords panel (plugins/linkedrecords/views/panel.twig).
 *
 * Every change is sent to /crelish/linked-records/<action> right away; the
 * panel then fetches its markup again and replaces itself. All listeners are
 * delegated from the document, so a replaced panel needs no set-up, and the
 * script works wherever it loads (head or end of body): it touches no element
 * until an event arrives.
 *
 * The panel sits inside the parent's form: Enter in its inputs must never
 * submit that form, and its inputs carry no name.
 *
 * Edit, "+" without pick and "Neuen … anlegen" open the record's own CMS form
 * in a side panel (drawer, one per page, iframe in overlay mode). A successful
 * save there posts {source: 'crelish', type: 'saved', ctype, uuid} to this
 * window (OverlaySaveSignal); the drawer then closes, a newly created picked
 * record is linked where the editor started, and the list is fetched again.
 */
(function () {
  'use strict';

  var ROOT = '[data-lr-root]';
  var SEARCH_DELAY = 200;

  function rootOf(el) {
    return el && el.closest ? el.closest(ROOT) : null;
  }

  function urls(root) {
    return JSON.parse(root.getAttribute('data-urls'));
  }

  function meta(name) {
    var el = document.querySelector('meta[name="' + name + '"]');
    return el ? el.getAttribute('content') : '';
  }

  function encode(params) {
    var body = new URLSearchParams();
    Object.keys(params).forEach(function (key) {
      var value = params[key];
      if (Array.isArray(value)) {
        value.forEach(function (item) { body.append(key + '[]', item); });
      } else if (value !== null && value !== undefined) {
        body.append(key, value);
      }
    });
    return body;
  }

  /**
   * GET for panel/search, POST (with CSRF token) for the rest.
   * Accept: application/json, so an expired login gets a 403 instead of a
   * redirect to the login page whose markup would replace the panel.
   */
  function request(root, action, params) {
    var all = Object.assign({
      parentCtype: root.getAttribute('data-parent-ctype'),
      field: root.getAttribute('data-field'),
      parent: root.getAttribute('data-parent')
    }, params || {});
    var url = urls(root)[action];
    var options = {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
    };

    if (action === 'panel' || action === 'search') {
      options.method = 'GET';
      url += (url.indexOf('?') === -1 ? '?' : '&') + encode(all).toString();
    } else {
      options.headers['X-CSRF-Token'] = meta('csrf-token');
      options.body = encode(all);
    }

    return fetch(url, options).then(function (response) {
      if (!response.ok || response.redirected) {
        return response.json().catch(function () { return {}; }).then(function (data) {
          var error = new Error(data && data.message ? data.message : '');
          error.status = response.status;
          throw error;
        });
      }
      return action === 'panel' ? response.text() : response.json();
    });
  }

  /** A 409 carries the editor's message itself ("schon verknüpft"); anything else is a failure. */
  function showError(root, error) {
    var box = root.querySelector('.lr-error');
    if (!box) {
      return;
    }
    var detail = error && error.message;
    box.textContent = error && error.status === 409 && detail
      ? detail
      : box.getAttribute('data-message') + (detail ? ' (' + detail + ')' : '');
    box.hidden = false;
  }

  function setBusy(root, busy) {
    root.classList.toggle('is-busy', busy);
  }

  /**
   * Fetch the panel again and swap it in; sections the editor opened stay open.
   */
  function refresh(root) {
    var opened = Array.prototype.map.call(root.querySelectorAll('.lr-section.is-open'), function (section) {
      return section.getAttribute('data-section');
    });

    return request(root, 'panel').then(function (html) {
      var template = document.createElement('template');
      template.innerHTML = html.trim();
      var fresh = template.content.querySelector(ROOT);
      if (!fresh) {
        throw new Error('');
      }
      Array.prototype.forEach.call(fresh.querySelectorAll('.lr-section.is-collapsed'), function (section) {
        if (opened.indexOf(section.getAttribute('data-section')) !== -1) {
          toggleSection(section, true);
        }
      });
      root.replaceWith(fresh);
      return fresh;
    });
  }

  /**
   * Send a change, then refresh. Resolves with the action's JSON response.
   */
  function change(root, action, params) {
    setBusy(root, true);
    return request(root, action, params).then(function (data) {
      return refresh(root).then(function () { return data; });
    }).catch(function (error) {
      setBusy(root, false);
      showError(root, error);
      throw error;
    });
  }

  function ignore() {}

  function toggleSection(section, open) {
    var isOpen = open === undefined ? section.classList.contains('is-collapsed') : open;
    section.classList.toggle('is-collapsed', !isOpen);
    section.classList.toggle('is-open', isOpen);
    var button = section.querySelector('[data-lr-action="toggle"]');
    if (button) {
      button.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    }
  }

  function uuidsIn(el) {
    return Array.prototype.map.call(el.querySelectorAll('.lr-row'), function (row) {
      return row.getAttribute('data-uuid');
    });
  }

  /** Section and group of the place an add was started from */
  function target(el) {
    var section = el.closest('.lr-section');
    var group = el.closest('.lr-group');
    return {
      section: section ? section.getAttribute('data-section') : '',
      subsection: group ? group.getAttribute('data-subsection') : ''
    };
  }

  /**
   * Without pick: create the child (offline, listed right away) and open its
   * form in the side panel. Closing the panel without saving keeps it as created.
   */
  function addBare(root, where, trigger) {
    var key = rootKey(root);
    change(root, 'add', where).then(function (data) {
      var fresh = findRoot(key);
      if (fresh) {
        openDrawer(fresh, data.editUrl, {
          mode: 'edit',
          title: linkText(trigger),
          focus: { uuid: data.uuid, where: where }
        });
      }
    }).catch(ignore);
  }

  function add(root, anchor, where) {
    if (root.getAttribute('data-pick') === '1') {
      openPicker(root, anchor, where);
    } else {
      addBare(root, where, anchor);
    }
  }

  // Picker -------------------------------------------------------------------

  function closePicker(root) {
    var picker = root.querySelector('.lr-picker');
    if (picker) {
      picker.remove();
    }
  }

  function openPicker(root, anchor, where) {
    closePicker(root);
    var template = root.querySelector('template[data-lr-picker]');
    if (!template) {
      return;
    }
    var picker = template.content.firstElementChild.cloneNode(true);
    picker.setAttribute('data-section', where.section || '');
    picker.setAttribute('data-subsection', where.subsection || '');
    anchor.insertAdjacentElement('afterend', picker);
    var input = picker.querySelector('[data-lr-search]');
    input.focus();
    search(root, picker, '');
  }

  /** Resolves true once the results for q are shown (false when a newer search won). */
  function search(root, picker, q) {
    var seq = (picker._lrSeq || 0) + 1;
    picker._lrSeq = seq;
    return request(root, 'search', { q: q }).then(function (results) {
      if (picker._lrSeq !== seq) {
        return false;
      }
      picker._lrShown = q;
      var list = picker.querySelector('.lr-picker-results');
      list.textContent = '';
      results.forEach(function (result) {
        var item = document.createElement('li');
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'lr-picker-choice';
        button.setAttribute('data-lr-action', 'pick');
        button.setAttribute('data-uuid', result.uuid);
        button.textContent = result.title;
        item.appendChild(button);
        list.appendChild(item);
      });
      picker.querySelector('.lr-picker-empty').hidden = results.length > 0;
      return true;
    }).catch(function (error) {
      showError(root, error);
    });
  }

  // Group form ---------------------------------------------------------------

  function groupForm(el) {
    return el.closest('.lr-group-new').querySelector('.lr-group-form');
  }

  function submitGroup(root, el) {
    var form = groupForm(el);
    var input = form.querySelector('[data-lr-group-name]');
    var name = input.value.trim();
    if (name === '') {
      input.focus();
      return;
    }
    var where = { section: target(form).section, subsection: name };
    form.hidden = true;
    add(root, form, where);
  }

  // Clicks -------------------------------------------------------------------

  var actions = {
    toggle: function (root, button) {
      toggleSection(button.closest('.lr-section'));
    },
    bulk: function (root, button) {
      var uuids = uuidsIn(button.closest('[data-lr-scope]'));
      if (uuids.length) {
        change(root, 'state', { uuids: uuids, state: button.getAttribute('data-state') }).catch(ignore);
      }
    },
    add: function (root, button) {
      add(root, button, target(button));
    },
    'sort-alpha': function (root, button) {
      change(root, 'sort', { section: target(button).section }).catch(ignore);
    },
    adopt: function (root, button) {
      button.disabled = true;
      change(root, 'adopt', {}).catch(function () { button.disabled = false; });
    },
    'group-open': function (root, button) {
      var form = groupForm(button);
      form.hidden = false;
      form.querySelector('[data-lr-group-name]').focus();
    },
    'group-next': function (root, button) {
      submitGroup(root, button);
    },
    'group-cancel': function (root, button) {
      var form = groupForm(button);
      form.querySelector('[data-lr-group-name]').value = '';
      form.hidden = true;
    },
    pick: function (root, button) {
      var picker = button.closest('.lr-picker');
      change(root, 'add', {
        section: picker.getAttribute('data-section'),
        subsection: picker.getAttribute('data-subsection'),
        pick: button.getAttribute('data-uuid')
      }).catch(ignore);
    },
    'picker-close': function (root) {
      closePicker(root);
    },
    edit: function (root, link) {
      var row = link.closest('.lr-row');
      openDrawer(root, link.getAttribute('href'), {
        mode: 'edit',
        title: row ? row.querySelector('.lr-title').textContent.trim() : '',
        focus: { uuid: row ? row.getAttribute('data-uuid') : null, where: target(link) }
      });
    },
    create: function (root, link) {
      var picker = link.closest('.lr-picker');
      var where = {
        section: picker ? picker.getAttribute('data-section') : '',
        subsection: picker ? picker.getAttribute('data-subsection') : ''
      };
      openDrawer(root, link.getAttribute('href'), {
        mode: 'create',
        where: where,
        title: linkText(link),
        focus: { uuid: null, where: where }
      });
    },
    remove: function (root, button) {
      button.closest('.lr-row').classList.add('is-confirming');
    },
    'remove-cancel': function (root, button) {
      button.closest('.lr-row').classList.remove('is-confirming');
    },
    'remove-confirm': function (root, button) {
      change(root, 'remove', { uuid: button.closest('.lr-row').getAttribute('data-uuid') }).catch(ignore);
    }
  };

  /** Ctrl/Cmd/Shift/Alt-click on a link: let the browser open it in a tab or window */
  function opensElsewhere(event, el) {
    return el.tagName === 'A' && (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0);
  }

  document.addEventListener('click', function (event) {
    var button = event.target.closest ? event.target.closest('[data-lr-action]') : null;
    var root = rootOf(button);
    if (!root) {
      return;
    }
    if (root.classList.contains('is-busy')) {
      // Enter on a focused edit/create link still fires click: never load the overlay form in this tab
      if (button.tagName === 'A' && !opensElsewhere(event, button)) {
        event.preventDefault();
      }
      return;
    }
    if (opensElsewhere(event, button)) {
      stale = true;
      return;
    }
    var handler = actions[button.getAttribute('data-lr-action')];
    if (handler) {
      event.preventDefault();
      handler(root, button);
    }
  });

  // Switches -----------------------------------------------------------------

  document.addEventListener('change', function (event) {
    var input = event.target;
    if (!input.matches || !input.matches('[data-lr-switch]')) {
      return;
    }
    var root = rootOf(input);
    if (!root) {
      return;
    }
    if (root.classList.contains('is-busy')) {
      input.checked = !input.checked;
      return;
    }
    var row = input.closest('.lr-row');
    change(root, 'state', { uuids: [row.getAttribute('data-uuid')], state: input.checked ? '2' : '1' }).catch(function () {
      input.checked = !input.checked;
    });
  });

  // Keyboard: Enter must not submit the parent form --------------------------

  document.addEventListener('keydown', function (event) {
    var root = rootOf(event.target);
    if (!root) {
      return;
    }
    if (event.key === 'Enter' && event.target.matches('input')) {
      event.preventDefault();
      if (event.target.matches('[data-lr-group-name]')) {
        submitGroup(root, event.target);
      } else if (event.target.matches('[data-lr-search]')) {
        pickFirst(root, event.target);
      }
    } else if (event.key === 'Escape' && event.target.matches('[data-lr-search]')) {
      event.preventDefault();
      closePicker(root);
    }
  });

  var searchTimer = null;

  /**
   * Enter in the search links the first hit, but only a hit for what is typed now:
   * while the shown results belong to an older query, search first, then pick.
   */
  function pickFirst(root, input) {
    var picker = input.closest('.lr-picker');
    var pick = function () {
      var first = picker.querySelector('[data-lr-action="pick"]');
      if (first && picker.isConnected) {
        first.click();
      }
    };
    if (picker._lrShown === input.value) {
      pick();
      return;
    }
    clearTimeout(searchTimer);
    var q = input.value;
    search(root, picker, q).then(function (current) {
      if (current && input.value === q) {
        pick();
      }
    });
  }

  document.addEventListener('input', function (event) {
    if (!event.target.matches || !event.target.matches('[data-lr-search]')) {
      return;
    }
    var root = rootOf(event.target);
    var picker = event.target.closest('.lr-picker');
    var q = event.target.value;
    clearTimeout(searchTimer);
    searchTimer = setTimeout(function () { search(root, picker, q); }, SEARCH_DELAY);
  });

  // Drag and drop (native HTML5, by the handle) -------------------------------

  var drag = null;

  function rowAfter(list, y) {
    var rows = list.querySelectorAll(':scope > .lr-row:not(.is-dragging)');
    for (var i = 0; i < rows.length; i++) {
      var box = rows[i].getBoundingClientRect();
      if (y < box.top + box.height / 2) {
        return rows[i];
      }
    }
    return null;
  }

  document.addEventListener('dragstart', function (event) {
    var handle = event.target.closest ? event.target.closest('.lr-handle') : null;
    var root = rootOf(handle);
    if (!root || root.classList.contains('is-busy')) {
      return;
    }
    var row = handle.closest('.lr-row');
    drag = { root: root, row: row, dropped: false, moved: false };
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', row.getAttribute('data-uuid'));
    if (event.dataTransfer.setDragImage) {
      event.dataTransfer.setDragImage(row, 16, 16);
    }
    row.classList.add('is-dragging');
  });

  document.addEventListener('dragover', function (event) {
    if (!drag) {
      return;
    }
    var list = event.target.closest ? event.target.closest('.lr-rows') : null;
    if (!list || rootOf(list) !== drag.root) {
      return;
    }
    event.preventDefault();
    event.dataTransfer.dropEffect = 'move';
    var after = rowAfter(list, event.clientY);
    if (after === null) {
      if (list.lastElementChild !== drag.row) {
        list.appendChild(drag.row);
        drag.moved = true;
      }
    } else if (after !== drag.row && after.previousElementSibling !== drag.row) {
      list.insertBefore(drag.row, after);
      drag.moved = true;
    }
  });

  document.addEventListener('drop', function (event) {
    if (!drag) {
      return;
    }
    var list = drag.row.closest('.lr-rows');
    if (!list || rootOf(list) !== drag.root) {
      return;
    }
    event.preventDefault();
    drag.dropped = true;
    if (!drag.moved) {
      return;
    }
    var root = drag.root;
    change(root, 'reorder', {
      section: list.getAttribute('data-section'),
      subsection: list.getAttribute('data-subsection'),
      uuids: uuidsIn(list)
    }).catch(function (error) {
      // Put the rows back as stored, then say why
      refresh(root).then(function (fresh) {
        showError(fresh, error);
      }).catch(ignore);
    });
  });

  // Back from a child form in another tab -----------------------------------------

  /**
   * Set when a child form was opened in another tab (modified or middle click on
   * an edit/create link): when the editor comes back, the panels are fetched
   * again so names entered there show. The side panel does not set it; it
   * refreshes on its own save signal.
   */
  var stale = false;

  document.addEventListener('auxclick', function (event) {
    var link = event.target.closest ? event.target.closest('a[data-lr-action]') : null;
    if (event.button === 1 && rootOf(link)) {
      stale = true;
    }
  });

  function refreshWhenBack() {
    if (!stale || document.visibilityState === 'hidden') {
      return;
    }
    var skipped = false;
    Array.prototype.forEach.call(document.querySelectorAll(ROOT), function (root) {
      // Leave a panel alone while the editor is working in it; it is refreshed next time
      if (root.classList.contains('is-busy') || isDrawerOpen() || root.querySelector('.lr-picker, .is-confirming, .lr-group-form:not([hidden])')) {
        skipped = true;
      } else {
        refresh(root).catch(ignore);
      }
    });
    stale = skipped;
  }

  window.addEventListener('focus', refreshWhenBack);
  document.addEventListener('visibilitychange', refreshWhenBack);

  document.addEventListener('dragend', function () {
    if (!drag) {
      return;
    }
    var current = drag;
    drag = null;
    current.row.classList.remove('is-dragging');
    // Dropped outside a list: put the row back where it was
    if (!current.dropped && current.moved) {
      refresh(current.root).catch(ignore);
    }
  });

  // Side panel (drawer) ----------------------------------------------------------

  /**
   * One drawer per page, appended to <body> (outside the parent's form) on first
   * use. `session` describes the open drawer: which panel it belongs to (by its
   * attributes, the element itself is replaced by every refresh), the flow
   * ('edit' also covers "+" without pick; 'create' links the saved record), the
   * ctype whose save is expected and where focus goes back afterwards.
   */
  var drawer = null;
  var session = null;

  function rootKey(root) {
    return {
      parentCtype: root.getAttribute('data-parent-ctype'),
      field: root.getAttribute('data-field'),
      parent: root.getAttribute('data-parent')
    };
  }

  function findRoot(key) {
    var roots = document.querySelectorAll(ROOT);
    for (var i = 0; i < roots.length; i++) {
      if (roots[i].getAttribute('data-parent-ctype') === key.parentCtype
        && roots[i].getAttribute('data-field') === key.field
        && roots[i].getAttribute('data-parent') === key.parent) {
        return roots[i];
      }
    }
    return null;
  }

  function isDrawerOpen() {
    return session !== null;
  }

  function buildDrawer(closeLabel) {
    var el = document.createElement('div');
    el.className = 'lr-drawer';
    el.setAttribute('aria-hidden', 'true');
    el.innerHTML =
      '<div class="lr-drawer-backdrop" data-lr-drawer-close></div>' +
      '<div class="lr-drawer-panel" role="dialog" aria-modal="true">' +
      '<div class="lr-drawer-bar">' +
      '<span class="lr-drawer-title"></span>' +
      '<button type="button" class="btn btn-sm btn-outline-secondary lr-drawer-close" data-lr-drawer-close></button>' +
      '</div>' +
      '<iframe class="lr-drawer-frame"></iframe>' +
      '</div>';
    el.querySelector('.lr-drawer-close').textContent = closeLabel || 'Schliessen';

    el.addEventListener('click', function (event) {
      if (event.target.closest('[data-lr-drawer-close]')) {
        closeDrawer();
      }
    });

    // Escape inside the form closes too (same origin), but only when it is not meant for a
    // dialog, picker or dropdown of the form: Bootstrap's modal closes on Escape without
    // preventing it, and by the time the event bubbles up the modal has already lost .show.
    // So whether such a widget is open is decided in the capture phase, before any handler ran.
    el.querySelector('iframe').addEventListener('load', function () {
      var doc;
      try {
        doc = this.contentDocument;
      } catch (e) {
        return; // A page of another origin: nothing to listen to
      }
      if (!doc) {
        return;
      }
      var forWidget = null;
      doc.addEventListener('keydown', function (event) {
        forWidget = event.key === 'Escape' && widgetOpen(doc, event.target) ? event : null;
      }, true);
      doc.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && event !== forWidget && !event.defaultPrevented && isDrawerOpen()) {
          closeDrawer();
        }
      });
    });

    document.body.appendChild(el);
    return el;
  }

  /**
   * Open modals, dialogs, pickers and dropdowns of the form in the drawer (Bootstrap, native,
   * Trumbowyg, select2, flatpickr, the asset connector's file picker)
   */
  var WIDGET_OPEN = '.modal.show, [aria-modal="true"], dialog[open], .trumbowyg-modal, '
    + '.select2-container--open, .dropdown-menu.show, .flatpickr-calendar.open, .image-selector-modal';
  var WIDGET = '.modal, [role="dialog"], dialog, .trumbowyg-modal, .image-selector-modal';

  function widgetOpen(doc, target) {
    return !!doc.querySelector(WIDGET_OPEN) || !!(target && target.closest && target.closest(WIDGET));
  }

  /**
   * @param {Element} root   the panel the drawer works for
   * @param {string} url     edit or create form, overlay mode
   * @param {{mode: string, title: string, where?: object, focus: object}} options
   */
  function openDrawer(root, url, options) {
    if (!drawer) {
      drawer = buildDrawer(root.getAttribute('data-close-label'));
    }
    var absolute = new URL(url, window.location.href);
    session = {
      key: rootKey(root),
      mode: options.mode,
      where: options.where || null,
      ctype: absolute.searchParams.get('ctype'),
      focus: options.focus,
      // Only a control of the panel; after "+" without pick the click target is already replaced
      trigger: rootOf(document.activeElement) ? document.activeElement : null
    };

    var title = options.title || '';
    drawer.querySelector('.lr-drawer-title').textContent = title;
    drawer.querySelector('.lr-drawer-panel').setAttribute('aria-label', title);
    var frame = drawer.querySelector('iframe');
    frame.setAttribute('title', title);
    frame.src = absolute.href;

    drawer.setAttribute('aria-hidden', 'false');
    drawer.classList.add('is-open');
    document.documentElement.classList.add('lr-drawer-open');
    drawer.querySelector('.lr-drawer-close').focus();
  }

  /** Close and empty the drawer; focus goes back to where the editor was. */
  function closeDrawer() {
    if (!drawer || !session) {
      return;
    }
    var closed = session;
    session = null;
    drawer.classList.remove('is-open');
    drawer.setAttribute('aria-hidden', 'true');
    document.documentElement.classList.remove('lr-drawer-open');
    drawer.querySelector('iframe').src = 'about:blank';
    restoreFocus(closed);
  }

  /** The trigger, or its counterpart in a refreshed panel */
  function restoreFocus(closed) {
    var el = closed.trigger && closed.trigger.isConnected ? closed.trigger : null;
    var root = findRoot(closed.key);
    if (!el && root) {
      var focus = closed.focus || {};
      var row = focus.uuid ? root.querySelector('.lr-row[data-uuid="' + cssEscape(focus.uuid) + '"]') : null;
      if (row) {
        el = row.querySelector('[data-lr-action="edit"]');
      } else if (focus.where) {
        var section = root.querySelector('.lr-section[data-section="' + cssEscape(focus.where.section || '') + '"]');
        var group = section ? section.querySelector('.lr-group[data-subsection="' + cssEscape(focus.where.subsection || '') + '"]') : null;
        el = (group || section || root).querySelector('[data-lr-action="add"]');
      }
    }
    if (el && el.focus) {
      el.focus();
    }
  }

  function cssEscape(value) {
    return window.CSS && CSS.escape ? CSS.escape(value) : String(value).replace(/["\\]/g, '\\$&');
  }

  /** "+ Neuen Sponsor anlegen" -> "Neuen Sponsor anlegen", for the drawer's title */
  function linkText(el) {
    return el.textContent.replace(/^\s*\+\s*/, '').trim();
  }

  /** Once the panel is refreshed after a save in the drawer, focus goes back into it */
  function afterDrawerChange(closed, promise) {
    promise.then(function () {
      restoreFocus(closed);
    }).catch(ignore);
  }

  window.addEventListener('message', function (event) {
    var data = event.data;
    if (event.origin !== window.location.origin || !data || data.source !== 'crelish' || data.type !== 'saved') {
      return;
    }
    if (!drawer || !session || event.source !== drawer.querySelector('iframe').contentWindow) {
      return;
    }
    if (data.ctype !== session.ctype || typeof data.uuid !== 'string' || data.uuid === '') {
      return;
    }

    var closed = session;
    closeDrawer();
    var root = findRoot(closed.key);
    if (!root) {
      return;
    }

    if (closed.mode === 'create') {
      // Link the new record where the editor started, like a pick
      afterDrawerChange(closed, change(root, 'add', {
        section: closed.where ? closed.where.section : '',
        subsection: closed.where ? closed.where.subsection : '',
        pick: data.uuid
      }));
    } else {
      setBusy(root, true);
      afterDrawerChange(closed, refresh(root).catch(function (error) {
        setBusy(root, false);
        showError(root, error);
        throw error;
      }));
    }
  });

  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && isDrawerOpen() && !event.defaultPrevented) {
      event.preventDefault();
      closeDrawer();
    }
  });

  // Keep focus inside the open drawer (it is modal)
  document.addEventListener('focusin', function (event) {
    if (isDrawerOpen() && drawer && !drawer.contains(event.target)) {
      drawer.querySelector('.lr-drawer-close').focus();
    }
  });
})();

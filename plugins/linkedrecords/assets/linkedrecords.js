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
   * Without pick: create the child and open its form. The tab is opened
   * synchronously, inside the click, so popup blockers let it through.
   */
  function addBare(root, where) {
    stale = true;
    var tab = window.open('', '_blank');
    change(root, 'add', where).then(function (data) {
      if (tab) {
        // Absolute: the blank tab has no page to resolve a relative URL against
        tab.location.href = new URL(data.editUrl, window.location.href).href;
      }
    }).catch(function () {
      if (tab) {
        tab.close();
      }
    });
  }

  function add(root, anchor, where) {
    if (root.getAttribute('data-pick') === '1') {
      openPicker(root, anchor, where);
    } else {
      addBare(root, where);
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

  document.addEventListener('click', function (event) {
    var button = event.target.closest ? event.target.closest('[data-lr-action]') : null;
    var root = rootOf(button);
    if (!root || root.classList.contains('is-busy')) {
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

  // Back from a child form (new tab) ---------------------------------------------

  /**
   * Set when an entry was created or a child form opened in another tab: when the
   * editor comes back, the panels are fetched again so names entered there show.
   */
  var stale = false;

  document.addEventListener('click', function (event) {
    var link = event.target.closest ? event.target.closest('a[target="_blank"]') : null;
    if (rootOf(link)) {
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
      if (root.classList.contains('is-busy') || root.querySelector('.lr-picker, .is-confirming, .lr-group-form:not([hidden])')) {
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
})();

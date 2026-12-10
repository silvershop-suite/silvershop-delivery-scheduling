/**
 * The day and time choice in the checkout.
 *
 * The server sends one radio list with every choice of every shipping method on the form. This script
 * - shows only the choices of the selected shipping method, and nothing for a method that asks nothing;
 * - lets the customer pick a day first and then one of that day's times (off with
 *   SchedulePickerField.day_first: false). The radio list stays what is sent.
 */
(function () {
  // More days than this: the last place becomes "Later".
  var PLACES = 6;

  function json(list, name) {
    try { return JSON.parse(list.getAttribute(name) || '{}'); } catch (e) { return {}; }
  }

  function selectedContext(list) {
    var form = list.closest('form');
    var picked = form && (form.querySelector('input[type="radio"][name$="ShippingMethodID"]:checked')
      || form.querySelector('select[name$="ShippingMethodID"]'));
    return (picked && json(list, 'data-schedule-methods')[picked.value]) || list.getAttribute('data-schedule-default') || '';
  }

  function rows(list) {
    return Array.from(list.querySelectorAll('li')).filter(function (li) { return !li.hidden; });
  }

  function inputOf(li) { return li.querySelector('input'); }

  function toggle(element, attribute, on) {
    if (element) { element.toggleAttribute(attribute, on); }
  }

  function Picker(list) {
    this.list = list;
    this.form = list.closest('form');
    this.holder = list.closest('fieldset') || list.closest('[id$="_Holder"]') || list.parentElement;
    this.dayFirst = list.hasAttribute('data-schedule-day-first');
    this.expanded = false;
    if (this.dayFirst) { this.build(); }
    this.sync();

    var self = this;
    if (this.form) {
      this.form.addEventListener('change', function (event) {
        var name = (event.target && event.target.name) || '';
        if (name.slice(-16) === 'ShippingMethodID') {
          self.expanded = false;
          self.sync();
        }
      });
    }
  }

  // The title the site shows with the field becomes the title of the days; the times get their own.
  Picker.prototype.build = function () {
    var list = this.list;
    this.title = this.holder.querySelector('legend, label[for="' + CSS.escape(list.id) + '"], [id="title-' + CSS.escape(list.id) + '"]');
    this.days = document.createElement('ul');
    this.days.setAttribute('data-schedule-days', '');
    this.days.setAttribute('role', 'radiogroup');
    this.timeTitle = document.createElement('p');
    this.timeTitle.setAttribute('data-schedule-time-title', '');
    this.timeTitle.id = list.id + '_TimeTitle';
    this.timeTitle.textContent = list.getAttribute('data-schedule-time-label');
    list.setAttribute('role', 'radiogroup');
    list.setAttribute('aria-labelledby', this.timeTitle.id);
    list.before(this.days, this.timeTitle);
  };

  Picker.prototype.sync = function () {
    var context = selectedContext(this.list);
    var first = null;
    var checked = null;
    this.list.querySelectorAll('li').forEach(function (li) {
      var input = inputOf(li);
      var show = (li.getAttribute('data-contexts') || '').split(' ').indexOf(context) !== -1;
      li.hidden = !show;
      input.disabled = !show;
      if (show && !first) { first = input; }
      if (show && input.checked) { checked = input; }
    });
    if (!checked && first) { first.checked = true; }

    toggle(this.holder, 'data-schedule-hidden', context === 'none');
    var empty = this.list.parentNode.querySelector('[data-schedule-empty]');
    if (empty) { empty.hidden = !!first || context === 'none'; }
    if (this.dayFirst) { this.draw(context); }
  };

  // One entry per day, in order; "as soon as possible" has no day and is an entry of its own.
  Picker.prototype.entries = function () {
    var entries = [];
    rows(this.list).forEach(function (li) {
      var day = li.getAttribute('data-day') || '';
      var entry = entries.find(function (other) { return other.day === day; });
      if (!entry) {
        entry = { day: day, name: li.getAttribute('data-day-name'), date: li.getAttribute('data-day-date'), rows: [], times: false };
        entries.push(entry);
      }
      entry.rows.push(li);
      entry.times = entry.times || !!li.querySelector('[data-schedule-time-part]');
    });
    return entries;
  };

  Picker.prototype.draw = function (context) {
    var self = this;
    var entries = this.entries();
    var isChosen = function (entry) { return entry.rows.some(function (li) { return inputOf(li).checked; }); };
    var chosen = entries.findIndex(isChosen);
    var all = this.expanded || entries.length <= PLACES || chosen >= PLACES - 1;
    var title = json(this.list, 'data-schedule-titles')[context];

    if (title && this.title) { this.title.textContent = title; }
    if (title) { this.days.setAttribute('aria-label', title); }
    this.days.textContent = '';
    (all ? entries : entries.slice(0, PLACES - 1)).forEach(function (entry, index) {
      var item = document.createElement('li');
      var input = document.createElement('input');
      var label = document.createElement('label');
      input.type = 'radio';
      input.name = self.list.id + '_Day';
      input.id = self.list.id + '_Day' + index;
      // Belongs to no form, so it isn't sent: the radio list is.
      input.setAttribute('form', '');
      input.checked = index === chosen;
      input.addEventListener('change', function (event) {
        event.stopPropagation();
        if (!isChosen(entry)) { inputOf(entry.rows[0]).checked = true; }
        self.times(entries, entry);
      });
      label.htmlFor = input.id;
      self.text(label, entry.name, entry.date);
      item.append(input, label);
      self.days.append(item);
    });
    if (!all) { this.days.append(this.later(context)); }
    toggle(this.days, 'data-schedule-hidden', entries.length === 0);
    this.times(entries, entries[chosen]);
  };

  Picker.prototype.text = function (element, name, date) {
    var main = document.createElement('span');
    main.textContent = name;
    element.append(main);
    if (date) {
      var small = document.createElement('small');
      small.textContent = date;
      element.append(' ', small);
    }
  };

  Picker.prototype.later = function (context) {
    var self = this;
    var item = document.createElement('li');
    var button = document.createElement('button');
    button.type = 'button';
    this.text(button, this.list.getAttribute('data-schedule-later'), this.list.getAttribute('data-schedule-later-days'));
    button.addEventListener('click', function () {
      self.expanded = true;
      self.draw(context);
      self.days.querySelectorAll('input')[PLACES - 1].focus();
    });
    item.append(button);
    return item;
  };

  // Only the chosen day's times; no times at all for a choice of a day only.
  Picker.prototype.times = function (entries, chosen) {
    entries.forEach(function (entry) {
      entry.rows.forEach(function (li) { toggle(li, 'data-schedule-other-day', entry !== chosen); });
    });
    var hide = !chosen || !chosen.times;
    toggle(this.list, 'data-schedule-hidden', hide);
    toggle(this.timeTitle, 'data-schedule-hidden', hide);
  };

  function init() {
    document.querySelectorAll('[data-schedule-picker]').forEach(function (list) { new Picker(list); });
  }

  if (document.readyState !== 'loading') { init(); } else { document.addEventListener('DOMContentLoaded', init); }
})();

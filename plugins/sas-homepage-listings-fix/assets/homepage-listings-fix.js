
(function () {
  'use strict';

  function ready(callback) {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', callback, { once: true });
    } else {
      callback();
    }
  }

  function hasProducts(panel) {
    return Boolean(
      panel &&
      panel.querySelector(
        'ul.products li.product, .products .product, li.product'
      )
    );
  }

  function emptyCopy(key) {
    if (key === 'ending') {
      return {
        icon: '↗',
        title: 'No live SAS auctions are ending at the moment.',
        text: 'The fixed-price catalogue remains available while the next auction opportunities are prepared.',
        link: '/auctions/',
        label: 'View current catalogue →'
      };
    }

    if (key === 'new') {
      return {
        icon: '+',
        title: 'No newly listed auction products are available yet.',
        text: 'New specialist assets will appear here automatically after they are published.',
        link: '/auctions/',
        label: 'Browse all assets →'
      };
    }

    return {
      icon: '£',
      title: 'No fixed-price products are currently available.',
      text: 'Please check the full catalogue or return when new Buy It Now assets have been added.',
      link: '/shop/',
      label: 'Visit Buy It Now →'
    };
  }

  function addEmptyState(panel, key) {
    if (!panel || hasProducts(panel) || panel.querySelector('.sas-ending__empty')) {
      return;
    }

    var content = emptyCopy(key);
    var wrapper = document.createElement('div');
    wrapper.className = 'sas-ending__empty';

    var icon = document.createElement('span');
    icon.className = 'sas-ending__empty-icon';
    icon.setAttribute('aria-hidden', 'true');
    icon.textContent = content.icon;

    var copy = document.createElement('div');
    copy.className = 'sas-ending__empty-copy';

    var title = document.createElement('h3');
    title.className = 'sas-ending__empty-title';
    title.textContent = content.title;

    var text = document.createElement('p');
    text.className = 'sas-ending__empty-text';
    text.textContent = content.text;

    var link = document.createElement('a');
    link.className = 'sas-ending__empty-link';
    link.href = content.link;
    link.textContent = content.label;

    copy.appendChild(title);
    copy.appendChild(text);
    wrapper.appendChild(icon);
    wrapper.appendChild(copy);
    wrapper.appendChild(link);
    panel.appendChild(wrapper);
  }

  function initialiseSection(section) {
    if (!section || section.dataset.sasListingsFixed === 'yes') {
      return;
    }

    section.dataset.sasListingsFixed = 'yes';

    var tabs = Array.prototype.slice.call(
      section.querySelectorAll('.sas-ending__tab')
    );
    var panels = Array.prototype.slice.call(
      section.querySelectorAll('.sas-ending__panel')
    );

    if (!tabs.length || !panels.length) {
      return;
    }

    var panelMap = {};
    panels.forEach(function (panel) {
      var key = panel.getAttribute('data-panel-content');
      if (key) {
        panelMap[key] = panel;
        addEmptyState(panel, key);
      }
    });

    function activate(key) {
      if (!panelMap[key]) {
        return;
      }

      tabs.forEach(function (tab) {
        var isActive = tab.getAttribute('data-panel') === key;
        tab.classList.toggle('is-active', isActive);
        tab.setAttribute('aria-selected', isActive ? 'true' : 'false');
      });

      panels.forEach(function (panel) {
        var isActive =
          panel.getAttribute('data-panel-content') === key;
        panel.classList.toggle('is-active', isActive);
        panel.hidden = !isActive;
      });
    }

    tabs.forEach(function (tab) {
      tab.addEventListener('click', function () {
        activate(tab.getAttribute('data-panel'));
      });
    });

    var preferredOrder = ['ending', 'new', 'buy'];
    var firstPopulated = preferredOrder.find(function (key) {
      return hasProducts(panelMap[key]);
    });

    /*
     * The homepage currently has fixed-price products but may have no
     * published auction products. Select the first populated group so the
     * section never opens as an unexplained blank area.
     */
    activate(firstPopulated || 'ending');

    var note = section.querySelector('.sas-ending__dynamic > div:last-child');
    if (note) {
      note.innerHTML =
        '<strong>Live catalogue view.</strong> ' +
        'The first available listing group is selected automatically. ' +
        'Empty auction groups display a clear status message instead of a blank panel.';
    }
  }

  ready(function () {
    document.querySelectorAll('.sas-ending').forEach(initialiseSection);
  });
})();

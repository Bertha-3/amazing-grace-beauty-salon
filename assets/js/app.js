document.addEventListener('DOMContentLoaded', function () {
  var menuToggle = document.querySelector('.menu-toggle');
  var mainNav = document.querySelector('.main-nav');
  if (menuToggle && mainNav) {
    menuToggle.addEventListener('click', function () {
      var isOpen = mainNav.classList.toggle('is-open');
      menuToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    });
  }

  var adminMenuToggle = document.querySelector('.admin-menu-toggle');
  var sidebar = document.querySelector('.admin-sidebar');
  if (adminMenuToggle && sidebar) {
    adminMenuToggle.addEventListener('click', function () {
      sidebar.classList.toggle('is-open');
    });
  }

  document.querySelectorAll('form[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (event) {
      if (!window.confirm(form.getAttribute('data-confirm'))) event.preventDefault();
    });
  });

  var dateInput = document.querySelector('[data-booking-date]');
  var slots = document.querySelector('.time-slots');
  if (dateInput && slots) {
    var labels = {
      '09:00': '9:00 AM',
      '10:30': '10:30 AM',
      '12:00': '12:00 PM',
      '13:30': '1:30 PM',
      '15:00': '3:00 PM',
      '16:30': '4:30 PM'
    };
    var refreshSlots = function () {
      if (!dateInput.value) return;
      slots.setAttribute('aria-busy', 'true');
      fetch('available-slots.php?date=' + encodeURIComponent(dateInput.value), {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin'
      }).then(function (response) {
        return response.json().then(function (data) {
          if (!response.ok) throw new Error(data.error || 'Could not load appointment times.');
          return data;
        });
      }).then(function (data) {
        slots.replaceChildren();
        if (data.closed) {
          var closed = document.createElement('p');
          closed.className = 'form-hint';
          closed.textContent = 'The salon is closed on this day. Please choose Tuesday to Saturday.';
          slots.appendChild(closed);
          return;
        }
        Object.keys(labels).forEach(function (time) {
          var taken = data.booked.indexOf(time) !== -1;
          var label = document.createElement('label');
          label.className = 'time-slot' + (taken ? ' is-booked' : '');
          var input = document.createElement('input');
          input.type = 'radio';
          input.name = 'appointment_time';
          input.value = time + ':00';
          input.required = true;
          input.disabled = taken;
          var text = document.createElement('span');
          text.textContent = labels[time] + (taken ? ' · Taken' : '');
          label.appendChild(input);
          label.appendChild(text);
          slots.appendChild(label);
        });
      }).catch(function (error) {
        slots.replaceChildren();
        var message = document.createElement('p');
        message.className = 'form-hint';
        message.textContent = error.message + ' Refresh the page to try again.';
        slots.appendChild(message);
      }).finally(function () {
        slots.removeAttribute('aria-busy');
      });
    };
    dateInput.addEventListener('change', refreshSlots);
    refreshSlots();
  }

  var bookingType = document.querySelector('[data-booking-type]');
  var specialDetails = document.querySelector('.special-booking-details');
  if (bookingType && specialDetails) {
    var updateSpecialBooking = function () {
      var isSpecial = bookingType.value === 'special';
      specialDetails.hidden = !isSpecial;
      specialDetails.querySelectorAll('[data-special-required]').forEach(function (field) {
        field.required = isSpecial;
      });
    };
    bookingType.addEventListener('change', updateSpecialBooking);
    updateSpecialBooking();
  }

  var checkoutRegion = document.getElementById('checkout-region');
  var checkoutSummary = document.querySelector('[data-checkout-subtotal]');
  if (checkoutRegion && checkoutSummary) {
    var updateCheckoutTotal = function () {
      var region = checkoutRegion.value.trim().toLowerCase();
      var fee = ['accra', 'greater accra', 'greater accra region'].indexOf(region) === -1
        ? Number(checkoutRegion.getAttribute('data-outside-fee') || 0)
        : 0;
      var subtotal = Number(checkoutSummary.getAttribute('data-checkout-subtotal') || 0);
      var currency = 'GH₵';
      var shipping = document.querySelector('[data-shipping-fee]');
      if (shipping) shipping.textContent = currency + fee.toFixed(2);
      document.querySelectorAll('[data-checkout-total]').forEach(function (total) {
        total.textContent = currency + (subtotal + fee).toFixed(2);
      });
    };
    checkoutRegion.addEventListener('input', updateCheckoutTotal);
    checkoutRegion.addEventListener('change', updateCheckoutTotal);
    updateCheckoutTotal();
  }

  var copyReport = document.querySelector('[data-copy-report]');
  if (copyReport) {
    copyReport.addEventListener('click', function () {
      var report = document.querySelector('[data-report-copy-source]');
      if (!report || !navigator.clipboard) {
        window.alert('Copy is unavailable in this browser. Use Export CSV or Print / Save as PDF.');
        return;
      }
      var reportCopy = report.cloneNode(true);
      var expenseForm = reportCopy.querySelector('.expense-form');
      if (expenseForm) {
        var expensePanel = expenseForm.closest('.admin-panel');
        expenseForm.remove();
        var expenseHeading = expensePanel && expensePanel.querySelector('h2');
        if (expenseHeading) expenseHeading.textContent = 'Recorded expenses';
      }
      reportCopy.querySelectorAll('form, button, a').forEach(function (element) {
        element.remove();
      });
      reportCopy.querySelectorAll('.admin-panel').forEach(function (panel) {
        if (panel.querySelector('.trend-list')) panel.remove();
      });
      navigator.clipboard.writeText(reportCopy.innerText).then(function () {
        copyReport.textContent = 'Report copied';
      }).catch(function () {
        window.alert('Could not copy the report. Try Export CSV or Print / Save as PDF.');
      });
    });
  }
});

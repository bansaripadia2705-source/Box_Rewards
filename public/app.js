// Progressive enhancements for Box Rewards
(function () {
  'use strict';

  // 1. 3-State Theme Switcher: Light -> Eye Protection -> Dark -> Light
  var root = document.documentElement;
  var themes = ['light', 'eye-protect', 'dark'];
  var themeIcons = {
    'light': '☀️',
    'eye-protect': '🛡️',
    'dark': '🌙'
  };
  var themeLabels = {
    'light': 'Light',
    'eye-protect': 'Eye Shield',
    'dark': 'Dark'
  };

  var savedTheme = localStorage.getItem('br-theme');
  if (savedTheme && themes.indexOf(savedTheme) !== -1) {
    root.setAttribute('data-theme', savedTheme);
  } else {
    var sysDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
    savedTheme = sysDark ? 'dark' : 'light';
    root.setAttribute('data-theme', savedTheme);
  }

  function updateThemeButton(theme) {
    var btn = document.getElementById('theme-toggle');
    if (!btn) return;
    var iconEl = btn.querySelector('.theme-icon');
    var labelEl = btn.querySelector('.theme-label');
    if (iconEl) iconEl.textContent = themeIcons[theme] || '☀️';
    if (labelEl) labelEl.textContent = themeLabels[theme] || 'Theme';
    btn.setAttribute('title', 'Current: ' + (themeLabels[theme] || theme) + ' mode (Click to switch)');
  }
  updateThemeButton(savedTheme);

  var themeBtn = document.getElementById('theme-toggle');
  if (themeBtn) {
    themeBtn.addEventListener('click', function () {
      var current = root.getAttribute('data-theme') || 'light';
      var idx = themes.indexOf(current);
      var nextTheme = themes[(idx + 1) % themes.length];
      root.setAttribute('data-theme', nextTheme);
      localStorage.setItem('br-theme', nextTheme);
      updateThemeButton(nextTheme);
    });
  }

  // 2. Smart Box Code Input Auto-Formatting (XXXX-XXXX-XXXX)
  function formatCode(raw) {
    var v = raw.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 12);
    var parts = v.match(/.{1,4}/g);
    return { formatted: parts ? parts.join('-') : '', cleanLen: v.length };
  }

  document.querySelectorAll('input.code').forEach(function (el) {
    var form = el.closest('form');
    var counter = form ? form.querySelector('[data-code-count]') : null;

    function sync(preserveCursor) {
      var pos = el.selectionStart || 0;
      var before = el.value.slice(0, pos).replace(/[^A-Za-z0-9]/g, '').length;
      var res = formatCode(el.value);
      el.value = res.formatted;

      if (preserveCursor && document.activeElement === el) {
        var newPos = 0, seen = 0;
        for (var i = 0; i < res.formatted.length && seen < before; i++) {
          newPos++;
          if (res.formatted[i] !== '-') seen++;
        }
        if (before > 0 && before % 4 === 0 && res.formatted[newPos] === '-') newPos++;
        el.setSelectionRange(newPos, newPos);
      }

      if (counter) {
        counter.textContent = res.cleanLen + ' / 12 characters';
        counter.classList.toggle('ready', res.cleanLen === 12);
      }
    }

    el.addEventListener('input', function () { sync(true); });
    sync(false);
  });

  // 3. Quick Demo Code Pill Autofill
  document.querySelectorAll('[data-demo-code]').forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      e.preventDefault();
      var code = btn.getAttribute('data-demo-code') || '';
      var inp = document.getElementById('box-code') || document.querySelector('input.code');
      if (inp) {
        inp.value = code;
        inp.dispatchEvent(new Event('input', { bubbles: true }));
        inp.focus();
        inp.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }
    });
  });

  // 4. One-Click Clipboard Paste
  document.querySelectorAll('[data-paste-target]').forEach(function (btn) {
    if (!navigator.clipboard || !navigator.clipboard.readText) {
      btn.style.display = 'none';
      return;
    }
    btn.addEventListener('click', function () {
      var target = document.getElementById(btn.getAttribute('data-paste-target'));
      if (!target) return;
      navigator.clipboard.readText().then(function (txt) {
        target.value = txt;
        target.dispatchEvent(new Event('input', { bubbles: true }));
        target.focus();
      }).catch(function () { target.focus(); });
    });
  });

  // 5. Password Show/Hide Toggle
  document.querySelectorAll('[data-pw-toggle]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var inp = btn.parentElement.querySelector('input');
      if (!inp) return;
      var show = inp.type === 'password';
      inp.type = show ? 'text' : 'password';
      btn.textContent = show ? 'Hide' : 'Show';
    });
  });

  // 6. Custom Confirmation Dialog
  var dlg = document.getElementById('confirm-dialog');
  var dlgMsg = document.getElementById('confirm-message');
  var dlgOk = document.getElementById('confirm-ok');
  var dlgCancel = document.getElementById('confirm-cancel');
  var pendingForm = null;

  if (dlg && typeof dlg.showModal === 'function') {
    dlgCancel.addEventListener('click', function () { pendingForm = null; dlg.close(); });
    dlgOk.addEventListener('click', function () {
      var f = pendingForm;
      pendingForm = null;
      dlg.close();
      if (f) {
        f.dataset.confirmed = '1';
        HTMLFormElement.prototype.submit.call(f);
      }
    });
    dlg.addEventListener('click', function (e) {
      if (e.target === dlg) { pendingForm = null; dlg.close(); }
    });
  }

  document.querySelectorAll('form[data-confirm]').forEach(function (f) {
    f.addEventListener('submit', function (e) {
      if (f.dataset.confirmed === '1') return;
      var msg = f.dataset.confirm;
      if (dlg && typeof dlg.showModal === 'function') {
        e.preventDefault();
        pendingForm = f;
        dlgMsg.textContent = msg;
        var isDanger = !!f.querySelector('button.danger');
        dlgOk.className = isDanger ? 'danger' : 'tape';
        dlg.showModal();
        dlgOk.focus();
      } else if (!confirm(msg)) {
        e.preventDefault();
      }
    });
  });

  // 7. Flash Dismissal
  var fl = document.querySelector('.flash');
  if (fl) {
    var close = fl.querySelector('.flash-close');
    function hideFlash() {
      fl.classList.add('hiding');
      setTimeout(function () { fl.remove(); }, 250);
    }
    if (close) close.addEventListener('click', hideFlash);
    if (fl.classList.contains('ok')) setTimeout(hideFlash, 7000);
  }

  // 8. Confetti Celebration for Success
  function launchConfetti() {
    var canvas = document.getElementById('confetti-canvas');
    if (!canvas || !canvas.getContext) return;
    var ctx = canvas.getContext('2d');
    canvas.width = window.innerWidth;
    canvas.height = window.innerHeight;

    var particles = [];
    var colors = ['#f59e0b', '#d97706', '#10b981', '#6366f1', '#ec4899', '#3b82f6'];
    for (var i = 0; i < 90; i++) {
      particles.push({
        x: canvas.width / 2 + (Math.random() * 200 - 100),
        y: canvas.height * 0.35,
        vx: (Math.random() - 0.5) * 14,
        vy: Math.random() * -12 - 4,
        size: Math.random() * 8 + 4,
        color: colors[Math.floor(Math.random() * colors.length)],
        rotation: Math.random() * 360,
        spin: (Math.random() - 0.5) * 12,
        alpha: 1
      });
    }

    var animFrame;
    function render() {
      ctx.clearRect(0, 0, canvas.width, canvas.height);
      var alive = false;
      for (var i = 0; i < particles.length; i++) {
        var p = particles[i];
        p.x += p.vx;
        p.y += p.vy;
        p.vy += 0.35; // gravity
        p.rotation += p.spin;
        p.alpha -= 0.012;

        if (p.alpha > 0) {
          alive = true;
          ctx.save();
          ctx.translate(p.x, p.y);
          ctx.rotate((p.rotation * Math.PI) / 180);
          ctx.globalAlpha = Math.max(0, p.alpha);
          ctx.fillStyle = p.color;
          ctx.fillRect(-p.size / 2, -p.size / 2, p.size, p.size);
          ctx.restore();
        }
      }
      if (alive) {
        animFrame = requestAnimationFrame(render);
      } else {
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        cancelAnimationFrame(animFrame);
      }
    }
    render();
  }

  // Trigger confetti if a positive earn / claim flash message is present
  var okFlash = document.querySelector('.flash.ok');
  if (okFlash && (okFlash.textContent.indexOf('earned') !== -1 || okFlash.textContent.indexOf('claimed') !== -1 || okFlash.textContent.indexOf('Success') !== -1)) {
    setTimeout(launchConfetti, 100);
  }

  // 9. Batch CSV Download + Table Reload
  var batchForm = document.querySelector('form[data-csv-download]');
  if (batchForm && window.fetch) {
    batchForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var submitBtn = batchForm.querySelector('button[type="submit"], button:not([type])');
      if (submitBtn) submitBtn.disabled = true;
      fetch(batchForm.getAttribute('action') || window.location.pathname, {
        method: 'POST',
        body: new FormData(batchForm),
        credentials: 'same-origin'
      }).then(function (res) {
        var ct = res.headers.get('content-type') || '';
        if (!res.ok || ct.indexOf('text/csv') === -1) {
          window.location.reload();
          return null;
        }
        var disp = res.headers.get('content-disposition') || '';
        var m = disp.match(/filename="([^"]+)"/);
        var fname = m ? m[1] : 'batch-codes.csv';
        return res.blob().then(function (blob) { return { blob: blob, fname: fname }; });
      }).then(function (item) {
        if (!item) return;
        var url = URL.createObjectURL(item.blob);
        var a = document.createElement('a');
        a.href = url;
        a.download = item.fname;
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(function () { URL.revokeObjectURL(url); window.location.reload(); }, 600);
      }).catch(function () {
        if (submitBtn) submitBtn.disabled = false;
        batchForm.removeAttribute('data-csv-download');
        HTMLFormElement.prototype.submit.call(batchForm);
      });
    });
  }

  // 10. Reactive Cursor Mousemove Tracking & Dynamic Spotlight Glow
  document.addEventListener('mousemove', function (e) {
    var target = e.target.closest('.card, .reward, .stat, .hero-box');
    if (!target) return;
    var rect = target.getBoundingClientRect();
    var x = e.clientX - rect.left;
    var y = e.clientY - rect.top;
    target.style.setProperty('--mouse-x', x + 'px');
    target.style.setProperty('--mouse-y', y + 'px');
  }, { passive: true });

  // 11. Reactive Button Ripple Wave Micro-Interaction
  document.addEventListener('click', function (e) {
    var btn = e.target.closest('button, .btn, .chip');
    if (!btn) return;
    var rect = btn.getBoundingClientRect();
    var circle = document.createElement('span');
    var d = Math.max(rect.width, rect.height);
    circle.style.width = circle.style.height = d + 'px';
    circle.style.left = (e.clientX - rect.left - d / 2) + 'px';
    circle.style.top = (e.clientY - rect.top - d / 2) + 'px';
    circle.className = 'ripple-wave';
    btn.appendChild(circle);
    setTimeout(function () { circle.remove(); }, 600);
  });
})();

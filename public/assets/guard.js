/* Nexora page guard: melindungi pengunjung dari iklan jahat (malvertising / "ClickFix").
   1) Halaman tidak bisa dialihkan otomatis ke domain lain oleh script iklan (klik pengunjung tetap jalan).
   2) Perintah berbahaya (powershell, mshta, cmd /c, ...) tidak bisa disalin diam-diam ke clipboard.
   3) Lapisan palsu "verifikasi" yang menyuruh menekan Win+R / Ctrl+V dihapus begitu muncul. */
(function () {
  'use strict';
  var base = location.hostname.replace(/^www\./, '');
  function same(u) {
    try { var h = new URL(u, location.href).hostname.replace(/^www\./, ''); return h === base || h.slice(-base.length - 1) === '.' + base; }
    catch (e) { return true; }
  }
  var BAD = /(powershell|pwsh|mshta|cmd(\.exe)?\s*\/[ck]|curl\s+-|wget\s+http|iwr\s|invoke-(webrequest|expression|restmethod)|iex\s*[\(\$]|start-process|bitsadmin|certutil|rundll32|regsvr32|wscript|cscript|frombase64string|\.hta\b|\.ps1\b|\.vbs\b)/i;
  var LURE = /(\b(win(dows)?|⊞)\s*(key\s*)?\+\s*r\b|press\s+(the\s+)?win(dows)?\s*(key)?|run\s+dialog|ctrl\s*\+\s*v[\s\S]{0,120}enter|verification\s+(id|steps)[\s\S]{0,200}(ctrl|win)|cmd\s+in\s+the\s+input)/i;

  // 1. Tolak pengalihan halaman otomatis ke domain lain
  if (window.navigation && navigation.addEventListener) {
    navigation.addEventListener('navigate', function (e) {
      if (!e.userInitiated && e.cancelable && e.destination && !same(e.destination.url)) { e.preventDefault(); }
    });
  }

  // 2. Penjaga clipboard
  try {
    var cb = navigator.clipboard;
    if (cb && cb.writeText) {
      var wt = cb.writeText.bind(cb);
      cb.writeText = function (t) { return BAD.test(String(t)) ? Promise.reject(new Error('blocked')) : wt(t); };
    }
  } catch (e) {}
  try {
    var ex = document.execCommand;
    document.execCommand = function (cmd) {
      if (String(cmd).toLowerCase() === 'copy') {
        var s = String(document.getSelection() || ''), a = document.activeElement;
        if (a && typeof a.value === 'string') { s += ' ' + a.value; }
        if (BAD.test(s)) { return false; }
      }
      return ex.apply(document, arguments);
    };
  } catch (e) {}
  document.addEventListener('copy', function (e) {
    try { var d = e.clipboardData && e.clipboardData.getData('text/plain'); if (d && BAD.test(d)) { e.clipboardData.setData('text/plain', ''); e.preventDefault(); } } catch (x) {}
  }, false);

  // 3. Hapus lapisan "verifikasi" palsu dan iframe asing yang menutupi layar
  var SKIP = /^(SCRIPT|STYLE|NOSCRIPT|TEMPLATE|TEXTAREA)$/;
  function textOf(n) {
    var out = '', w = document.createTreeWalker(n, NodeFilter.SHOW_TEXT, {
      acceptNode: function (t) { return t.parentNode && SKIP.test(t.parentNode.nodeName) ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT; }
    });
    while (w.nextNode() && out.length < 20000) { out += w.currentNode.nodeValue + ' '; }
    return out;
  }
  function covers(n) {
    var st = getComputedStyle(n), r = n.getBoundingClientRect();
    return (st.position === 'fixed' || st.position === 'absolute') && r.width > innerWidth * 0.5 && r.height > innerHeight * 0.5;
  }
  function check(n) {
    if (!n || n.nodeType !== 1 || SKIP.test(n.nodeName) || n === document.body || n === document.documentElement) { return; }
    if (n.tagName === 'IFRAME') {
      if (n.src && !same(n.src)) { setTimeout(function () { if (n.isConnected && covers(n)) { n.remove(); } }, 300); }
      return;
    }
    if (LURE.test(textOf(n))) { n.remove(); }
  }
  // lapisan yang ditulis saat halaman dimuat (document.write) atau belakangan
  function sweep() {
    if (!document.body) { return; }
    var els = document.body.querySelectorAll('div,section,aside,dialog,iframe');
    for (var i = 0; i < els.length; i++) {
      var el = els[i];
      if (!el.isConnected || !covers(el)) { continue; }
      if (el.tagName === 'IFRAME' ? (el.src && !same(el.src)) : LURE.test(textOf(el))) { el.remove(); }
    }
  }
  var ready = false;
  document.addEventListener('DOMContentLoaded', function () {
    ready = true; sweep();
    var k = 0, iv = setInterval(function () { sweep(); if (++k > 15) { clearInterval(iv); } }, 2000);
  });
  new MutationObserver(function (ms) {
    if (!ready) { return; }   // isi halaman dari server tidak diperiksa; hanya yang disisipkan script belakangan
    for (var i = 0; i < ms.length; i++) { var a = ms[i].addedNodes; for (var j = 0; j < a.length; j++) { check(a[j]); } }
  }).observe(document.documentElement, { childList: true, subtree: true });
})();

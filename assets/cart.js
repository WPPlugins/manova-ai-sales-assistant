/*
 * Manova abandoned cart reminders, on the checkout page only (and only when the shop owner turned them on).
 * When a valid mobile number is typed, it tells this shop (admin-ajax, the shop's own server) the number, the first name
 * and whether "Text me a reminder" is ticked; the shop does the rest. Works with the classic and the block checkout.
 */
(function () {
  "use strict";
  var cfg = window.manovaCart;
  if (!cfg || !window.fetch) return;
  var sent = "", timer = null, ticked = false;
  function find(selectors) {
    for (var i = 0; i < selectors.length; i++) { var el = document.querySelector(selectors[i]); if (el) return el; }
    return null;
  }
  function phoneField() { return find(["#billing_phone", "#billing-phone", "#shipping-phone", "input[autocomplete='tel']"]); }
  function nameField() { return find(["#billing_first_name", "#billing-first_name", "#shipping-first_name"]); }
  function box() { return find(["#manova_sms_reminder", "input[id*='manova-sms-reminder']", "input[id*='manova/sms-reminder']", "input[name*='manova/sms-reminder']"]); }
  function digits(v) {
    return String(v || "").replace(/[۰-۹]/g, function (d) { return String("۰۱۲۳۴۵۶۷۸۹".indexOf(d)); })
      .replace(/[٠-٩]/g, function (d) { return String("٠١٢٣٤٥٦٧٨٩".indexOf(d)); }).replace(/\D+/g, "");
  }
  function check() {
    var b = box();
    // The block checkout cannot start a box ticked: tick it once, as a click, so the checkout's own state follows.
    if (b && !ticked) { ticked = true; if (!b.checked && !b.dataset.manovaTouched) b.click(); }
    var p = phoneField();
    if (!p) return;
    var phone = digits(p.value);
    if (!/^(0098|98|0)?9\d{9}$/.test(phone)) return;
    // No box on the page (an old block checkout): no consent, so the shop keeps the cart but no texts are sent.
    var consent = b ? b.checked : false;
    var n = nameField();
    var key = phone + "|" + consent + "|" + (n ? n.value : "");
    if (key === sent) return;
    sent = key;
    var body = new URLSearchParams({ action: "manova_cart", nonce: cfg.nonce, phone: phone, consent: consent ? "1" : "0", name: n ? n.value : "" });
    fetch(cfg.ajax, { method: "POST", credentials: "same-origin", body: body }).catch(function () { sent = ""; });
  }
  function soon() { clearTimeout(timer); timer = setTimeout(check, 1200); }
  document.addEventListener("input", soon, true);
  document.addEventListener("change", function (e) {
    var b = box();
    if (b && e.target === b && e.isTrusted) b.dataset.manovaTouched = "1";
    soon();
  }, true);
  // Browsers' autofill does not always fire events.
  setInterval(check, 4000);
})();

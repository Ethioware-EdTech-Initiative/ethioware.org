/**
 * Sends each new response of the payment Google Form to the LMS, where Operations checks and verifies it.
 * Nothing is enrolled automatically.
 *
 * Setup (once):
 *  1. Open the form's response spreadsheet, Extensions > Apps Script, and paste this file.
 *  2. Project Settings > Script properties: add LMS_INTAKE_SECRET with the same value as in the LMS config.php.
 *  3. Triggers > Add trigger: sendPaymentToLms, From spreadsheet, On form submit.
 */
var LMS_URL = 'https://lms.ethioware.org/api/intake/payment';

function sendPaymentToLms(e) {
  var secret = PropertiesService.getScriptProperties().getProperty('LMS_INTAKE_SECRET');
  if (!secret || !e || !e.namedValues) { return; }

  // Column titles are matched by keyword so that small edits to a question do not break the sync.
  function field(words, not) {
    var titles = Object.keys(e.namedValues);
    for (var i = 0; i < titles.length; i++) {
      var t = titles[i].toLowerCase();
      var hit = words.some(function (w) { return t.indexOf(w) >= 0; });
      var excluded = (not || []).some(function (w) { return t.indexOf(w) >= 0; });
      if (hit && !excluded) { return String(e.namedValues[titles[i]][0] || ''); }
    }
    return '';
  }

  var body = JSON.stringify({
    name: field(['full name', 'name'], ['account', 'holder', 'telegram', 'user']),
    email: field(['email', 'e-mail']),
    program: field(['program', 'course', 'track']),
    package: field(['package']),
    transaction_ref: field(['transaction']),
    payer: field(['holder', 'account name', 'payer']),
    telegram: field(['telegram'])
  });
  var ts = String(Math.floor(Date.now() / 1000));
  var mac = Utilities.computeHmacSha256Signature(ts + '.' + body, secret, Utilities.Charset.UTF_8);
  var sig = mac.map(function (b) { return ('0' + (b & 0xff).toString(16)).slice(-2); }).join('');

  var res = UrlFetchApp.fetch(LMS_URL, {
    method: 'post',
    contentType: 'application/json; charset=utf-8',
    headers: { 'X-LMS-Timestamp': ts, 'X-LMS-Signature': sig },
    payload: Utilities.newBlob(body).getBytes(),
    muteHttpExceptions: true
  });
  if (res.getResponseCode() !== 200) {
    throw new Error('LMS did not accept the response: HTTP ' + res.getResponseCode());
  }
}

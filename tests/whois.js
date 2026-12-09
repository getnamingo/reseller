/* Regression for the adapted RDAP text formatter (no browser dependency). */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const script = fs.readFileSync(__dirname + '/../panel/public/whois.js','utf8');
function format(record) {
    const nodes = {
        'rdap-json': {textContent: JSON.stringify(record)},
        'rdap-result': {hidden: true, textContent: ''},
        'rdap-details': {open: true},
    };
    vm.runInNewContext(script, {document: {getElementById: id => nodes[id]}});
    return nodes;
}
const record = {
    ldhName: 'example.com',
    handle: '123',
    status: ['active'],
    events: [{eventAction:'registration',eventDate:'2026-01-01T00:00:00Z'}],
    nameservers: [{ldhName:'ns1.example.com'}],
    secureDNS: {delegationSigned: true},
    entities: [{roles:['registrar'], vcardArray:['vcard',[['fn',{},'text','Example Registrar']]],
        entities:[{roles:['abuse'],vcardArray:['vcard',[['email',{},'text','abuse@example.com']]]}]},
        {roles:['registrant'],vcardArray:['vcard',[['fn',{},'text','REDACTED FOR PRIVACY']]]}],
    notices:[{title:'Terms',description:['<img src=x onerror=alert(1)>']}],
};
const nodes = format(record);
assert.equal(nodes['rdap-result'].hidden,false);
assert.equal(nodes['rdap-details'].open,false);
for (const value of ['EXAMPLE.COM','active','2026-01-01','ns1.example.com','Example Registrar','abuse@example.com','REDACTED FOR PRIVACY','<img src=x onerror=alert(1)>']) {
    assert.ok(nodes['rdap-result'].textContent.includes(value),value);
}
assert.equal(nodes['rdap-result'].innerHTML,undefined);
const malformed = format({...record,events:[{eventDate:'unknown'}]});
assert.equal(malformed['rdap-details'].open,true);
assert.equal(malformed['rdap-result'].hidden,true);
console.log('OK RDAP formatting, text-only output and raw JSON fallback');

const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const batches = [];
let observe;
const context = {
    document: {currentScript: {dataset: {endpoint: '/events'}}, visibilityState: 'visible',
        querySelectorAll: () => [], addEventListener() {}},
    IntersectionObserver: class {constructor(cb) { observe = cb; } unobserve() {}},
    fetch: async (url, options) => batches.push(JSON.parse(options.body))
};
context.window = context;
vm.runInNewContext(fs.readFileSync('public_html/js/brand-traffic.js', 'utf8'), context);
const card = {target: {dataset: {catalogBrand: '12'}}, isIntersecting: true, intersectionRatio: 0.5};
observe([{...card, intersectionRatio: 0.1}]);
assert.equal(batches.length, 0);
observe([card, card]);
observe([card]);
assert.deepEqual(batches, [[12]]);

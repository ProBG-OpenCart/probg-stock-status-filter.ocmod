'use strict';
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');

const template = fs.readFileSync(process.argv[2], 'utf8');
assert.equal((template.match(/name="filter_stock_status_id"/g) || []).length, 1);
assert.ok(template.indexOf('name="filter_stock_status_id"') < template.indexOf('id="button-filter"'));
const script = template.match(/<script type="text\/javascript"><!--\s*([\s\S]*?)\/\/--><\/script>/)[1]
    .replace('{{ user_token }}', 'test-token');
const route = 'index.php?route=catalog/product&user_token=test-token';
const tests = [
    [{}, route],
    [{'#input-probg-stock-status': '7'}, route + '&filter_stock_status_id=7'],
    [{'#input-probg-stock-status': '5', "input[name='filter_name']": 'Test & ABC', "select[name='filter_status']": '0'},
        route + '&filter_name=Test%20%26%20ABC&filter_status=0&filter_stock_status_id=5']
];
for (const [values, expected] of tests) {
    let handler;
    const context = {
        $: selector => ({
            val: () => values[selector] ?? '',
            on: (event, callback) => {
                if (selector === '#button-filter' && event === 'click') handler = callback;
            }
        }),
        location: null
    };
    vm.createContext(context);
    vm.runInContext(script, context);
    assert.equal(typeof handler, 'function');
    handler();
    assert.equal(context.location, expected);
}
console.log('JavaScript: 3 filter URL cases passed');

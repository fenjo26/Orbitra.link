import test from 'node:test';
import assert from 'node:assert/strict';
import { campaignRowUrl, campaignFullUrl } from '../frontend/src/utils/campaignUrl.js';

// The campaigns list's copy button must give the same link as the editor.
const row = { alias: 'abc', domain_name: 'go.example' };
const source = JSON.stringify([
    { alias: 'ad_id', param: 'ad_id', macro: '{{ad.id}}' },
    { alias: 'x', param: 'x', macro: '' },
]);

test('own parameters win; macros stay raw, the rest is encoded', () => {
    const camp = { ...row, parameters_json: '{"utm_source":"face book","sub_id_1":"{{ad.id}}","tt":"__CID__","e":""}', source_parameters_json: source };
    assert.equal(campaignRowUrl(camp), 'https://go.example/abc?utm_source=face%20book&sub_id_1={{ad.id}}&tt=__CID__');
});

test('no own parameters: the traffic source gives them', () => {
    for (const parameters_json of [null, '', '[]', '{}', 'broken']) {
        assert.equal(campaignRowUrl({ ...row, parameters_json, source_parameters_json: source }), 'https://go.example/abc?ad_id={{ad.id}}');
    }
});

test('no parameters at all: the bare link', () => {
    assert.equal(campaignRowUrl(row), 'https://go.example/abc');
    assert.equal(campaignFullUrl('abc', 'go.example', {}), 'https://go.example/abc');
});

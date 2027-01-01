// The proxy field reads addresses the way core/pixel_proxy.php stores them.
// Usage: node tests/proxy_address_test.mjs
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { buildProxyAddress, parseProxyAddress } from '../frontend/src/utils/proxyAddress.js';

const helper = fileURLToPath(new URL('../core/pixel_proxy.php', import.meta.url));
const samples = ['1.2.3.4:8080', '1.2.3.4:80', 'http://px.example:80/', '1.2.3.4:8080:bob:s3cret', 'socks5://1.2.3.4:1080:bob:s3cret',
  'socks5://bob:p@ss/w#d@px.example:1080', 'http://bob:p%40ss@px.example:80', 'http://bob:100%@px.example:80', 'http://[::1]:8080',
  'ftp://1.2.3.4:21', 'px.example', '1.2.3.4', 'http://1.2.3.4:99999', 'not a proxy', '1.2.3.4:80 5.6.7.8:80', 'http://:pw@1.2.3.4:80'];
const php = JSON.parse(execFileSync('php', ['-r',
  'require $argv[1]; echo json_encode(array_map("orbitraPixelProxyNormalize", json_decode($argv[2])));', helper, JSON.stringify(samples)]));
samples.forEach((s, i) => {
  const parsed = parseProxyAddress(s);
  assert.equal(parsed ? buildProxyAddress(parsed) : null, php[i], s);
});
console.log(`proxy address: ${samples.length} samples match the server`);

const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const nodes = {};
const node = key => nodes[key] ||= {textContent:'',disabled:false,dataset:{server:'e46131db'},setAttribute(){},append(){},before(){},classList:{add(){},remove(){}},closest(){return this;}};
const controls=[node('power'),node('command')];
const document={hidden:false,documentElement:{dataset:{theme:'dark'}},getElementById(){return null;},createElement(){return node(Math.random());},querySelector(selector){if(selector==='.gc-theme-toggle')return null;return node(selector);},querySelectorAll(selector){return selector==='form[method="post"] button' ? controls : [node(selector)];}};
let requests=0;
vm.runInNewContext(fs.readFileSync(__dirname+'/../assets/workspace.js','utf8'),{document,localStorage:{getItem(){return 'dark';}},AbortController,setTimeout(){return 1;},clearTimeout(){},fetch:async()=>{requests++;return {status:401,ok:false};}});
setImmediate(()=>{
 assert.equal(node('[data-live-note]').textContent,'Your staff session expired. Sign in again before using server controls.');
 assert.ok(controls.every(button=>button.disabled));
 assert.match(node('[data-console]').textContent,/session expired/);
 assert.equal(requests,2);
 console.log('PASS: 401 shows a sign-in message, clears stale state and disables server actions.');
});

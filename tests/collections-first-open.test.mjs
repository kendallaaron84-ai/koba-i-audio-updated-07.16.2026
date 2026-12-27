import test from "node:test";
import assert from "node:assert/strict";
import vm from "node:vm";
import {readFileSync} from "node:fs";

const core = readFileSync(new URL("../assets/jubilee-core.js", import.meta.url), "utf8");
const chapterId = "ch_" + "a".repeat(32);
for (const [name, paid, principalType, status, freeChallenge, code, recover] of [
  ["inactive profile on verified free title", false, "firebase_uid", 403, true, "READER_PROFILE_UNAVAILABLE", true],
  ["paid", true, "firebase_uid", 403, true, "READER_PROFILE_UNAVAILABLE", false],
  ["server denied free", false, "firebase_uid", 403, false, "READER_PROFILE_UNAVAILABLE", false],
  ["entitlement denied", false, "firebase_uid", 403, true, "READER_MEDIA_ENTITLEMENT_REQUIRED", false],
  ["no anonymous loop", false, "anonymous_free", 403, true, "READER_PROFILE_UNAVAILABLE", false],
  ["outage retains session", false, "firebase_uid", 500, true, "READER_PROFILE_UNAVAILABLE", false],
]) test(name, async () => {
  const redirects = [], clears = [], requests = [], alert = {};
  const root = { getAttribute: key => ({"data-asset":"abk_test","data-studio-key":"studio","data-paid-publication":String(paid)})[key] };
  vm.runInNewContext(core, {
    URL, URLSearchParams, JubileeConfig:{dashboardUrl:"https://dashboard.example"},
    document:{querySelectorAll:()=>[], getElementById:id=>id==="jubilee-bloom-root"?root:alert},
    window:{location:{search:"?chapterId="+chapterId,replace:url=>redirects.push(url)},
      KobaReaderHandoff:{ready:Promise.resolve(),clearTenant:(...args)=>clears.push(args),
        sessionForAsset:()=>({principalType,assetId:"abk_test",tenantId:"studio",globalReaderToken:"fixture"})}},
    fetch:async url=>{requests.push(url);return {ok:false,status,json:async()=>({code,freeChallenge,error:"Denied"})}}
  });
  await new Promise(resolve=>setImmediate(resolve));
  assert.deepEqual(requests, ["https://dashboard.example/api/media/manifest?asset=abk_test"]);
  assert.deepEqual(redirects, recover ? ["https://dashboard.example/reader/free?assetId=abk_test&chapterId="+chapterId] : []);
  assert.equal(clears.length, status===403?1:0);
  if (!recover) assert.equal(alert.textContent,"Denied");
});

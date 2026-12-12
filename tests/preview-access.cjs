const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require('playwright');
global.window = {};
require('../preview-access.js');
const policy = window.stsPreviewAccess;
const app = {id:'BPL01',title:'Course Alpha',type:'BPL',department:'IT',ownerEmail:'staff@test',currentStage:'training',status:'pending'};
assert.deepEqual(policy.stages('general_manager'),['training','chairman','training_final']);
assert.deepEqual(policy.stages('pengerusi_besar'),['training','training_final']);
const account = role => ({role,email:role+'@test',department:'IT'});
const roles = ['training_section','head_of_department','general_manager','pengerusi_besar','training_section'];
const stages = ['training','hod','gm','chairman','training_final','completed'];
for (const role of [...new Set([...roles,'staff','finance','admin'])]) {
  const access = policy(account(role));
  stages.forEach((currentStage,i) => {
    const row = {...app,currentStage};
    assert.equal(access.canReview(row), i<5 && (role==='admin'||roles[i]===role));
    assert.equal(access.visible(row), ['staff','admin','training_section'].includes(role)||roles[i]===role);
    assert.equal(access.canReview({...row,ownerEmail:account(role).email}),false);
  });
}
for(const department of ['','HR']) assert.equal(policy({...account('head_of_department'),department}).visible({...app,currentStage:'hod'}),false);
assert.equal(policy(account('admin')).canReview({...app,ownerRole:'training_section'}),false);
assert.equal(policy(null).visible(app),false);
assert.equal(policy(account('finance')).visible({...app,reviewHistory:[{reviewerEmail:'finance@test'}]}),true);

(async()=>{
  const browser=await chromium.launch({executablePath:process.env.CHROMIUM_PATH});
  try {
    const page=await browser.newPage();
    const errors=[];
    page.on('pageerror',e=>errors.push(e.message));
    page.on('dialog',async dialog=>{errors.push(dialog.message());await dialog.dismiss()});
    await page.route('**/*',route=>{
      const url=new URL(route.request().url());
      const path=url.pathname.slice(1);
      return url.host==='sts.test' && /^[\w.-]+\.(html|css|js)$/.test(path) && fs.existsSync(path)
        ? route.fulfill({path}) : route.abort();
    });
    await page.addInitScript(()=>{
      window.bootstrap={Modal:{getOrCreateInstance:()=>({show(){},hide(){}})}};
    });
    const open=name=>page.goto('http://sts.test/'+name+'.html');
    await open('index');
    await page.evaluate(row=>localStorage.sedcoApplications=JSON.stringify([row]),app);
    const login=role=>page.evaluate(user=>localStorage.sedcoPreviewUser=JSON.stringify(user),account(role));
    for(const [i,role] of roles.entries()){
      await login(role);
      await open('submissions');
      await page.evaluate(()=>{
        document.querySelector('[data-review-decision="approved"]').click();
        document.querySelector('#quickReviewForm').dispatchEvent(new Event('submit',{cancelable:true}));
      });
      assert.deepEqual(errors,[]);
      const row=await page.evaluate(()=>JSON.parse(localStorage.sedcoApplications)[0]);
      assert.equal(row.currentStage,stages[i+1]);
      assert.equal(row.reviewHistory.length,i+1);
    }
    await login('staff');
    await open('application-status');
    assert.equal(await page.locator('.application-progress-step.is-done').count(),5);
    for(const [role,total] of [['training_section',5],['general_manager',1],['finance',0]]){
      await login(role);
      await open('approval-history');
      assert.equal(await page.textContent('#historyTotal'),String(total));
      await open('global-search');
      await page.fill('#globalSearchInput','Alpha');
      assert.equal((await page.textContent('#globalSearchResults')).includes('Alpha'),total>0);
      await open('training-calendar');
    }
    assert.deepEqual(errors,[]);
    console.log('Preview role and workflow checks passed');
  } finally {await browser.close()}
})().catch(error=>{console.error(error);process.exitCode=1});

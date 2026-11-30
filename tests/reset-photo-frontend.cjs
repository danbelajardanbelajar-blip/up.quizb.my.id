const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
let requests=[],notices=[],accepted=true,finish;
const ctx={console,URL,URLSearchParams,AbortController,store:{get:(k,f)=>f},debounce:f=>f,window:{location:{hash:'',origin:'https://quizb.my.id'}},document:{getElementById:()=>null},sessionStorage:{getItem:()=>null,setItem:()=>{}},setTimeout:()=>0,clearTimeout:()=>{},setInterval:()=>0,clearInterval:()=>{},confirm:()=>accepted,api:{post:async(action,body)=>{requests.push({action,body});return{message:'Reset complete'};}}};
vm.createContext(ctx);vm.runInContext(fs.readFileSync('assets/js/app.v5.js','utf8'),ctx);const app=ctx.QuizBApp();app.showToast=(...args)=>notices.push(args);
(async()=>{
 await app.resetStudentExamPhoto({id:7,name:'Student'},3);assert.equal(requests[0].action,'proctoring.reset_reference');assert.equal(requests[0].body.class_id,3);assert.equal(requests[0].body.user_id,7);assert.equal(app.resetExamPhotoUserId,null);
 await app.resetStudentExamPhoto({id:7,name:'Student'});assert.equal(requests[1].body.class_id,undefined);
 accepted=false;await app.resetStudentExamPhoto({id:7,name:'Student'},3);assert.equal(requests.length,2);accepted=true;
 ctx.api.post=async()=>new Promise(resolve=>finish=resolve);const pending=app.resetStudentExamPhoto({id:7,name:'Student'},3);assert.equal(app.resetExamPhotoUserId,7);await app.resetStudentExamPhoto({id:8,name:'Other'},3);finish({});await pending;assert.equal(app.resetExamPhotoUserId,null);
 ctx.api.post=async()=>{throw Error('Access denied')};await app.resetStudentExamPhoto({id:7,name:'Student'},3);assert.equal(app.resetExamPhotoUserId,null);assert.equal(notices.at(-1)[1],'error');
 console.log('PASS class scope, existing admin menu, cancellation, single flight, success/error busy cleanup');

 const preview = app.classReferencePreview();
 const dialog = { open: false, showModal() { this.open = true; } };
 preview.$refs = { classReferenceDialog: dialog };
 const student = { id: 7, name: 'Student' };
 const photo = 'data:image/jpeg;base64,dGVzdA==';
 ctx.api.post = async (action, body) => {
  assert.equal(action, 'proctoring.class_reference');
  assert.equal(body.user_id, 7);
  assert.equal(body.class_id, 3);
  return { photo };
 };
 await preview.openClassReference(student, 3);
 assert.equal(dialog.open, true);
 assert.equal(preview.referenceStudent, student.name);
 assert.equal(preview.referencePhoto, photo);
 dialog.open = false;
 preview.clearClassReference();
 assert.equal(preview.referencePhoto, '');

 ctx.api.post = async () => { throw Error('Foto acuan pelajar belum tersedia.'); };
 await preview.openClassReference(student, 3);
 assert.equal(preview.referenceError, 'Foto acuan pelajar belum tersedia.');
 assert.equal(preview.referenceRequest, null);
 dialog.open = false;

 ctx.api.post = async () => new Promise(resolve => { finish = resolve; });
 const pendingPreview = preview.openClassReference(student, 3);
 const signal = preview.referenceRequest.signal;
 dialog.open = false;
 preview.destroy();
 assert.equal(signal.aborted, true);
 finish({ photo });
 await pendingPreview;
 assert.equal(preview.referencePhoto, '');
 assert.equal(preview.referenceStudent, '');
 console.log('PASS scoped photo preview, missing photo, close cleanup, and cancellation');
})().catch(error=>{console.error(error);process.exitCode=1;});

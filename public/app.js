import { $,icon,api,state,notify,btn,el,div,field,select,submit,modal,small,date,pages,statuses,pill,uuid } from './ui.js?v=3'
const auth=$('#auth')
for(const node of document.querySelectorAll('[data-icon]'))node.replaceWith(icon(node.dataset.icon))
$('#eye').onclick=()=>{
 const visible=auth.password.type==='password'
 auth.password.type=visible?'text':'password'
 $('#eye').ariaPressed=String(visible)
 $('#eye').replaceChildren(icon(visible?'hide':'eye'))
}
$('#register-btn').onclick=()=>openRegister()
auth.onsubmit=async event=>{
 event.preventDefault()
 auth.querySelector('.btn.primary').disabled=true
 try{session(await api('login',Object.fromEntries(new FormData(auth))))}
 catch(error){auth.querySelector('[role=alert]').textContent=error.message}
 finally{auth.querySelector('.btn.primary').disabled=false}
}
async function init(){
 try{session(await api('session',{},true))}
 catch(error){if(error.status!==401)auth.querySelector('[role=alert]').textContent=error.message}
}
state.expire=()=>{
 session({})
 auth.querySelector('[role=alert]').textContent='เซสชันสิ้นสุดแล้ว กรุณาเข้าสู่ระบบอีกครั้ง'
 init()
}
function session(data){
 state.stop?.()
 state.epoch++
 Object.assign(state,{user:null,csrf:null},data)
 for(const dialog of document.querySelectorAll('dialog'))dialog.remove()
 auth.reset()
 if(auth.password.type==='text')$('#eye').click()
 auth.querySelector('[role=alert]').textContent=''
 for(const b of auth.querySelectorAll('.btn'))b.disabled=!state.csrf
 $('#app').replaceChildren()
 $('#login').hidden=!!state.user
 $('#app').hidden=!state.user
 if(state.user)dashboard()
}
init()
import {pushControl} from './push.js?v=4'
import {openChat,watch} from './chat.js?v=4'
import {adminPage} from './admin.js?v=7'

function openRegister(){
 const list=el('datalist')
 list.id='local-offices'
 const preview=el('small','')
 preview.setAttribute('aria-live','polite')
 const form=el('form','stack password-form',
  select('agency_type','ประเภทหน่วยงาน',[['','เลือกประเภทหน่วยงาน'],['municipality','เทศบาล'],['sao','องค์การบริหารส่วนตำบล'],['land','สำนักงานที่ดิน']]),
  field('agency_name','ชื่อหน่วยงาน / พื้นที่','text',{maxLength:150,autocomplete:'off',placeholder:'เลือกประเภทหน่วยงานก่อน',disabled:true}),
  preview,
  field('invite_code','รหัสเชิญ','text',{maxLength:64,autocomplete:'off',placeholder:'รหัสที่ได้รับจากผู้ดูแลระบบ'}),
  field('display_name','ชื่อ-นามสกุล เจ้าหน้าที่','text',{maxLength:150,placeholder:'ชื่อผู้รับผิดชอบ'}),
  field('email','อีเมล (เมลกลางของสำนักงานหรือเมลส่วนตัวสำหรับงาน)','email',{maxLength:254,autocomplete:'email',placeholder:'เช่น office@domain.go.th'}),
  field('username','ชื่อผู้ใช้','text',{maxLength:100,autocomplete:'username',placeholder:'ตัวอักษรภาษาอังกฤษ ตัวเลข . _ หรือ -'}),
  field('password','รหัสผ่าน','password',{autocomplete:'new-password',placeholder:'อย่างน้อย 12 ตัวอักษร'}),
  field('confirm','ยืนยันรหัสผ่าน','password',{autocomplete:'new-password',placeholder:'กรอกรหัสผ่านอีกครั้ง'}),
  btn('ส่งรหัส OTP ไปยังอีเมล',null,'btn primary'))
 form.noValidate=true
 const {agency_type,invite_code,agency_name,display_name,email,username,password,confirm}=form.elements
 const fields=[agency_type,agency_name,invite_code,display_name,email,username,password,confirm]
 form.append(list)
 agency_name.setAttribute('list',list.id)
 let offices=[]
 const short=(type,name)=>{
   const compact=name.trim().replace(/\s+/gu,'')
   const stripped=compact.replace(type==='municipality'?/^เทศบาล(?:ตำบล|เมือง|นคร)?/:type==='sao'?/^(องค์การบริหารส่วนตำบล|อบต\.?)/:/^สำนักงานที่ดิน(?:จังหวัด|สาขา)?/,'')
   return stripped||compact
 }
 function refreshOffice(){
   const type=agency_type.value
   const raw=agency_name.value.trim()
   const area=short(type,raw)
   const match=offices.find(a=>a.type===type&&short(type,a.name)===area)
   preview.hidden=!type||!area
   preview.textContent=match?match.name+(match.district?' · อำเภอ'+match.district:''):'จะใช้ชื่อหน่วยงานตามที่กรอก'
   const prefix=type==='municipality'?'เทศบาล':type==='sao'?'องค์การบริหารส่วนตำบล':'สำนักงานที่ดิน'
   return match?.name||(raw.startsWith(prefix)?raw:prefix+area)
 }
 function options(){
   const type=agency_type.value
   list.replaceChildren(...offices.filter(a=>a.type===type).map(a=>new Option(a.name,short(type,a.name))))
   refreshOffice()
 }
 agency_type.onchange=()=>{
   agency_name.disabled=!agency_type.value
   agency_name.value=''
   touched.delete(agency_name)
   agency_name.removeAttribute('aria-invalid')
   if(notes.get(agency_name))notes.get(agency_name).textContent=''
   agency_name.placeholder=agency_type.value==='municipality'?'เช่น สามโก้ หรือ เทศบาลตำบลสามโก้':agency_type.value==='sao'?'เช่น อบทม หรือ อบต.อบทม':agency_type.value==='land'?'เช่น จังหวัดอ่างทอง หรือ สาขาวิเศษชัยชาญ':'เลือกประเภทหน่วยงานก่อน'
   agency_name.parentElement.firstChild.textContent=agency_type.value==='municipality'?'ชื่อเทศบาล':agency_type.value==='sao'?'ชื่อองค์การบริหารส่วนตำบล':agency_type.value==='land'?'ชื่อสำนักงานที่ดิน':'ชื่อหน่วยงาน / พื้นที่'
   options()
   validate()
 }
 agency_name.addEventListener('input',refreshOffice)
 refreshOffice()
 api('registration.offices').then(rows=>{offices=rows;options()}).catch(()=>{preview.textContent='กรุณาพิมพ์ชื่อหน่วยงานของท่าน'})

 const touched=new Set()
 const encoder=new TextEncoder()
 const hints={email:'ระบบจะส่งรหัส OTP 6 หลักไปยังอีเมลนี้เพื่อยืนยัน',username:'ใช้ตัวอักษรภาษาอังกฤษ ตัวเลข . _ หรือ -',password:'อย่างน้อย 12 ตัวอักษร และไม่เกิน 72 ไบต์'}
 function problem(input){
   const val=input.value.trim()
   if(input===invite_code)return val?'':'กรุณากรอกรหัสเชิญ (Invite Code)'
   if(input===agency_type)return val?'':'กรุณาเลือกประเภทหน่วยงาน'
   if(input===agency_name)return !agency_type.value||short(agency_type.value,val)?'':'กรุณากรอกชื่อหน่วยงาน'
   if(input===display_name)return val?'':'กรุณากรอกชื่อ-นามสกุล เจ้าหน้าที่'
   if(input===email){
     if(!val)return 'กรุณากรอกอีเมล'
     if(!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val))return 'กรุณากรอกอีเมลที่ถูกต้อง'
     return ''
   }
   if(input===username){
     if(!input.value)return 'กรุณากรอกชื่อผู้ใช้'
     if(!/^[a-zA-Z0-9._-]+$/.test(input.value))return 'ใช้ได้เฉพาะตัวอักษรภาษาอังกฤษ ตัวเลข . _ หรือ -'
     return ''
   }
   if(input===password){
     if(!input.value)return 'กรุณากรอกรหัสผ่าน'
     if(encoder.encode(input.value).length>72)return 'รหัสผ่านยาวเกิน 72 ไบต์ กรุณาลดจำนวนตัวอักษร'
     const missing=12-Array.from(input.value).length
     return missing>0?'กรอกอีก '+missing+' ตัวอักษร ให้ครบ 12 ตัวอักษร':''
   }
   if(input===confirm){
     if(!input.value)return 'กรุณายืนยันรหัสผ่าน'
     return input.value===password.value?'':'รหัสผ่านไม่ตรงกัน'
   }
   return ''
 }
 const notes=new Map()
 function validate(){
   for(const input of touched){
     const error=problem(input)
     input.setAttribute('aria-invalid',String(!!error))
     const message=error||(hints[input.name]||'')
     const note=notes.get(input)
     if(note&&note.textContent!==message)note.textContent=message
   }
 }
 for(const input of fields){
   const note=el('span','password-note',hints[input.name]||'')
   note.id='reg-note-'+input.name
   note.setAttribute('aria-live','polite')
   input.setAttribute('aria-describedby',note.id)
   ;(input.closest('.password-field')||input).after(note)
   notes.set(input,note)
   input.oninput=()=>{touched.add(input);validate()}
   input.onblur=()=>{touched.add(input);validate()}
 }
 const dialog=modal('สมัครใช้งานสำหรับหน่วยงาน',form)
 submit(form,async data=>{
   fields.forEach(input=>touched.add(input))
   validate()
   const invalid=fields.find(input=>input.getAttribute('aria-invalid')==='true')
   if(invalid){invalid.focus();return}
   const payload={
     invite_code:data.invite_code.trim(),
     agency_type:data.agency_type,
     agency_name:data.agency_name.trim(),
     display_name:data.display_name.trim(),
     email:data.email.trim().toLowerCase(),
     username:data.username,
     password:data.password
   }
   const otpReq={
     invite_code:payload.invite_code,
     agency_type:payload.agency_type,
     agency_name:payload.agency_name,
     display_name:payload.display_name,
     email:payload.email,
     username:payload.username
   }
   await api('register.otp',otpReq)
   notify('ส่งรหัส OTP ไปยัง '+payload.email+' แล้ว')
   const row=(label,value)=>el('div','review-row',small(label),el('strong','',value))
   const summary=el('div','review-box',
     row('หน่วยงาน',refreshOffice()),
     row('บทบาท',payload.agency_type==='land'?'ผู้ส่ง':'ผู้รับ'),
     row('ชื่อ-นามสกุล เจ้าหน้าที่',payload.display_name),
     row('อีเมล',payload.email),
     row('ชื่อผู้ใช้',payload.username))
   const otpField=field('otp','รหัส OTP 6 หลักที่ได้รับทางอีเมล','text',{maxLength:6,inputMode:'numeric',autocomplete:'one-time-code',placeholder:'กรอกตัวเลข 6 หลัก'})
   const resend=btn('ส่งรหัส OTP อีกครั้ง',async()=>{
     await api('register.otp',otpReq)
     notify('ส่งรหัส OTP ใหม่ไปยัง '+payload.email+' แล้ว')
   })
   const confirmForm=el('form','stack',
     small('กรุณากรอกรหัส OTP 6 หลักที่ส่งไปยัง '+payload.email+' (อายุ 10 นาที)'),
     summary,
     otpField,
     btn('ยืนยันการสร้างบัญชี',null,'btn primary'),
     resend,
     btn('กลับไปแก้ไข',()=>check.close()))
   const check=modal('ยืนยัน OTP เพื่อสร้างบัญชี',confirmForm)
   submit(confirmForm,async({otp})=>{
     const res=await api('register',{...payload,otp:otp.trim()})
     check.close()
     dialog.close()
     session(res)
     notify('สมัครใช้งานเรียบร้อยแล้ว')
   })
 })
}
function passwordForm(){
 const form=el('form','stack password-form',
  field('current_password','รหัสผ่านเดิม','password',{autocomplete:'current-password'}),
  field('password','รหัสผ่านใหม่','password',{autocomplete:'new-password'}),
  field('confirm','ยืนยันรหัสผ่านใหม่','password',{autocomplete:'new-password'}),
  btn('บันทึกรหัสผ่าน',null,'btn primary'))
 form.noValidate=true
 const {current_password:current,password,confirm}=form.elements
 const fields=[current,password,confirm]
 const touched=new Set()
 const encoder=new TextEncoder()
 const hint='อย่างน้อย 12 ตัวอักษร และไม่เกิน 72 ไบต์'
 let rejected=false
 function problem(input){
   if(!input.value)return {current_password:'กรุณากรอกรหัสผ่านเดิม',password:'กรุณากรอกรหัสผ่านใหม่',confirm:'กรุณายืนยันรหัสผ่านใหม่'}[input.name]
   if(input===current&&rejected)return 'รหัสผ่านเดิมไม่ถูกต้อง กรุณาตรวจสอบอีกครั้ง'
   if(input===confirm)return input.value===password.value?'':'รหัสผ่านไม่ตรงกับรหัสผ่านใหม่'
   if(encoder.encode(input.value).length>72)return 'รหัสผ่านยาวเกิน 72 ไบต์ กรุณาลดจำนวนตัวอักษร'
   if(input===password){
     const missing=12-Array.from(password.value).length
     if(missing>0)return 'กรอกอีก '+missing+' ตัวอักษร ให้ครบ 12 ตัวอักษร'
     if(password.value===current.value)return 'รหัสผ่านใหม่ต้องต่างจากรหัสผ่านเดิม'
   }
   return ''
 }
 const notes=new Map()
 function validate(){
   for(const input of touched){
     const error=problem(input)
     input.setAttribute('aria-invalid',String(!!error))
     const message=error||(input===password?hint:'')
     const note=notes.get(input)
     if(note&&note.textContent!==message)note.textContent=message
   }
 }
 for(const input of fields){
   const note=el('span','password-note',input===password?hint:'')
   note.id='password-note-'+input.name
   note.setAttribute('aria-live','polite')
   input.setAttribute('aria-describedby',note.id)
   ;(input.closest('.password-field')||input).after(note)
   notes.set(input,note)
   input.oninput=()=>{
     if(input===current)rejected=false
     touched.add(input)
     validate()
   }
   input.onblur=()=>{touched.add(input);validate()}
 }
 return submit(form,async data=>{
    fields.forEach(input=>touched.add(input))
    validate()
    const invalid=fields.find(input=>input.getAttribute('aria-invalid')==='true')
    if(invalid){invalid.focus();return}
    delete data.confirm
    try{session(await api('password',data))}
    catch(e){
      if(e.status!==403||e.message!=='รหัสผ่านเดิมไม่ถูกต้อง')throw e
      if(current.value===data.current_password){
        rejected=true
        validate()
        current.focus()
      }
      return
    }
    notify('เปลี่ยนรหัสผ่านแล้ว')
 })
}

function profileModal(){
 const user=state.user
 const nameForm=el('form','stack',
   field('display_name','ชื่อ-นามสกุล','text',{maxLength:150,value:user.display_name||''}),
   btn('บันทึกชื่อ-นามสกุล',null,'btn primary'))
 submit(nameForm,async({display_name})=>{
   const res=await api('profile.update',{display_name})
   dialog.close()
   session(res)
   notify('บันทึกข้อมูลส่วนตัวแล้ว')
 })

 const currentEmail=el('div','review-box',
   el('div','review-row',small('อีเมลปัจจุบัน'),el('strong','',user.email?(user.email+(user.email_verified?' (ยืนยันแล้ว)':'')):'ยังไม่ได้ตั้งค่าอีเมล')))
 let pendingEmail=''
 const otpBox=el('div','stack')
 otpBox.hidden=true
 const otpInput=field('otp','รหัส OTP 6 หลักที่ส่งไปยังอีเมลใหม่','text',{maxLength:6,inputMode:'numeric',autocomplete:'one-time-code',placeholder:'กรอกตัวเลข 6 หลัก'})
 const verifyForm=el('form','stack',otpInput,btn('ยืนยันเปลี่ยนอีเมล',null,'btn primary'))
 submit(verifyForm,async({otp})=>{
   const res=await api('profile.emailVerify',{email:pendingEmail,otp:otp.trim()})
   dialog.close()
   session(res)
   notify('เปลี่ยนอีเมลเรียบร้อยแล้ว')
 })
 otpBox.append(verifyForm)

 const emailForm=el('form','stack',
   field('email','อีเมลใหม่ (เมลกลางของสำนักงานหรือเมลส่วนตัวสำหรับงาน)','email',{maxLength:254,autocomplete:'email',placeholder:'เช่น office@domain.go.th'}),
   btn('ส่งรหัส OTP ไปยังอีเมลใหม่',null,'btn'))
 submit(emailForm,async({email})=>{
   const clean=email.trim().toLowerCase()
   await api('profile.emailOtp',{email:clean})
   pendingEmail=clean
   otpBox.hidden=false
   verifyForm.otp.value=''
   verifyForm.otp.focus()
   notify('ส่งรหัส OTP ไปยัง '+clean+' แล้ว')
 })

 const dialog=modal('ข้อมูลส่วนตัว',el('div','stack',nameForm,el('hr','divider'),currentEmail,emailForm,otpBox))
}

function dashboard(){
 const user=state.user,admin=user.role==='admin',sender=user.role==='sender'
 const logout=btn('ออกจากระบบ',async()=>{
   const data=await api('logout')
   history.replaceState(null,'',location.pathname)
   session(data)
 },'navitem','logout')
 const interval=setInterval(async()=>{
   try{
     const data=await api('session',{},true)
     if(data.csrf!==state.csrf) state.expire()
   }catch{}
 },30000)
 state.stop=()=>clearInterval(interval)
 if(user.must_change){
   $('#app').append(el('main','reset panel',el('h1','','เปลี่ยนรหัสผ่านชั่วคราว'),passwordForm(),logout))
   return
 }
 const menu=admin?{users:['บัญชีผู้ใช้','user'],agencies:['หน่วยงาน','agency'],invitations:['รหัสเชิญ','lock'],mail:['คิวอีเมล','mail'],audit:['ประวัติการจัดการ','report']}:
 {tickets:[sender?'รายการส่ง':'รายการรับ','inbox'],reports:['รายงาน','report']}
 menu.guide=['คู่มือการใช้งาน','book']
 const nav=el('nav'),content=el('main','content'),crumb=el('span')
 const seal=Object.assign(el('img'),{src:'public/assets/seal.png',alt:'กรมที่ดิน'})
 const sidebar=el('aside','',el('div','brand',seal,div('DOL MOU',small('ระบบแจ้งข้อมูลล่วงหน้า'))),nav,
  el('div','account',small(user.agency_name||'ผู้ดูแลระบบ'),el('strong','',user.display_name),
   admin?'':pushControl(),
   btn('ข้อมูลส่วนตัว',()=>profileModal(),'navitem','user'),
   btn('เปลี่ยนรหัสผ่าน',()=>modal('เปลี่ยนรหัสผ่าน',passwordForm()),'navitem','lock'),logout))
 const toggle=btn('เมนู',openMenu,'navitem','menu')
 const top=el('header','bread',toggle,el('span','','หน้าหลัก'),icon('chevron'),crumb)
 $('#app').append(sidebar,div(top,content))
 const account=sidebar.lastChild
 function openMenu(){
   const dialog=modal('เมนู',div(nav,account),'mobile-menu')
   dialog.addEventListener('close',()=>sidebar.append(nav,account))
   dialog.onclick=e=>{if(e.target.closest('.navitem'))dialog.close()}
 }
 let current='tickets'
 state.refresh=()=>{}
 async function go(key){
   state.refresh=()=>{}
   current=key
   const body=div()
   for(const b of nav.children)b.ariaCurrent=String(b.dataset.key===key)
   crumb.textContent=menu[key][0]
   const heading=el('header','row',el('h1','',menu[key][0]))
   content.replaceChildren(heading,body)
   body.textContent='กำลังโหลด…'
   try{
     if(key==='guide')guide(body,admin)
     else if(admin)await adminPage(key,heading,body)
     else if(key==='tickets')await tickets(heading,body,sender)
     else await reports(body)
   }catch(e){body.replaceChildren(e.message,btn('ลองใหม่',()=>go(key)))}
 }
 const badge=el('span','nav-badge')
 badge.hidden=true
 state.setBadge=n=>{
   badge.hidden=!n
   badge.textContent=n>99?'99+':String(n)
 }
 state.syncBadge=admin?()=>{}:async()=>{
   try{
     const rows=await api('tickets.list',{status:'pending'},true)
     state.setBadge(rows.length)
   }catch{}
 }
 for(const [key,[label,symbol]] of Object.entries(menu)){
   const item=btn(label,()=>go(key),'navitem',symbol)
   item.dataset.key=key
   if(key==='tickets')item.append(badge)
   nav.append(item)
 }
 go(Object.keys(menu)[0])
 if(admin)return
 const stop=watch()
 const openLink=()=>{
   const match=location.hash.match(/^#ticket-([0-9a-f]{32})$/)
   if(match)api('tickets.resolve',{public_id:match[1]}).then(({id})=>openChat(id)).catch(e=>notify(e.message))
 }
 window.addEventListener('hashchange',openLink)
 openLink()
 state.stop=()=>{
   stop()
   clearInterval(interval)
   window.removeEventListener('hashchange',openLink)
 }
}

const dateFields=()=>[field('from','เข้าตั้งแต่วันที่','date',{required:false}),field('to','ถึงวันที่','date',{required:false})]
const clean=data=>Object.fromEntries(Object.entries(data).filter(([,v])=>v))
function metrics(counts){
 return Object.entries({total:'ทั้งหมด',...statuses}).map(([key,title])=>el('div','metric '+key,title,el('strong','',counts[key])))
}
const formatDestinations=rows=>rows.map(a=>[a.id,a.district?a.name+' · '+a.district:a.name])
async function tickets(heading,body,sender){
 const destinations=sender?await api('tickets.destinations'):[]
 if(!body.isConnected)return
 const options=formatDestinations(destinations)
 const summary=el('div','metrics'),list=div(),result=el('h2')
 let page=0,seq=0,params={}
 const filters=el('form','filters',
  field('q','ค้นหารายการ','search',{placeholder:'เลขเรื่อง ชื่อผู้ขอ หรือเรื่อง',required:false,maxLength:500}),
  select('status','สถานะ',[['','ทุกสถานะ'],...Object.entries(statuses)],false),
  ...dateFields(),
  sender?select('receiver_id','ปลายทาง',[['','ทุกหน่วยงาน'],...options],false):'',
  btn('ล้างค่า',()=>{filters.reset();apply()}))
 let timer
 const apply=async()=>{
  clearTimeout(timer)
  params=clean(Object.fromEntries(new FormData(filters)))
  if(params.receiver_id)params.receiver_id=+params.receiver_id
  page=0
  try{await load()}catch(e){if(e.message)notify(e.message)}
 }
 filters.onsubmit=e=>{e.preventDefault();apply()}
 filters.q.addEventListener('input',()=>{clearTimeout(timer);timer=setTimeout(apply,200)})
 filters.addEventListener('change',e=>{if(e.target!==filters.q)apply()})
 if(sender)heading.append(btn('สร้างรายการ',async()=>create(formatDestinations(await api('tickets.destinations'))),'btn primary','plus'))
 body.replaceChildren(summary,el('section','panel',filters,el('div','row list-title',result,btn('รีเฟรช',()=>load())),list))
 function card(t){
  const b=btn('',()=>openChat(t.id),'ticket')
  b.dataset.ticket=t.id
  b.append(div(el('strong','ref',t.case_number),small(date(t.visit_date))),
    div(el('strong','subject',t.subject),small(t.applicant+' · '+(sender?t.receiver_name:t.sender_name))),
    pill(t.status),t.unread?el('span','unread',t.unread+' ยังไม่อ่าน'):icon('chevron'))
  return b
 }
 async function load(background=false){
  const n=++seq
  const rows=await api('tickets.list',params,background)
  if(n!==seq||!body.isConnected)return
  const counts={total:rows.length,pending:0,blocked:0,closed:0,processing:0}
  for(const t of rows)counts[t.status]++
  if(!Object.keys(params).length)state.setBadge?.(counts.pending)
  else if(background)state.syncBadge?.()
  summary.replaceChildren(...metrics(counts))
  result.textContent='ผลการค้นหา '+rows.length+' รายการ'
  const focus=document.activeElement.dataset.ticket
  page=pages(list,rows,card,page,next=>{page=next})
  if(focus)list.querySelector('[data-ticket="'+focus+'"]')?.focus({preventScroll:true})
 }
 state.refresh=()=>load(true)
 await load()
}
function create(options){
 const today=new Date().toLocaleDateString('sv-SE',{timeZone:'Asia/Bangkok'})
 const placeholder=options.length?'เลือกหน่วยงาน':'ยังไม่มีหน่วยงานที่สมัครใช้งาน'
 const form=el('form','stack',small(state.user.agency_name+' · '+state.user.display_name),
   select('receiver_id','หน่วยงานปลายทาง',[['',placeholder],...options]),
   field('visit_date','วันเข้าติดต่อ','date',{min:today}),field('applicant','ชื่อผู้ขอ','text',{maxLength:200}),
   field('subject','เรื่อง','textarea',{maxLength:500}),field('note','หมายเหตุ (ถ้ามี)','textarea',{required:false,maxLength:10000}),
   btn('ตรวจสอบข้อมูล',null,'btn primary'))
 const dialog=modal('สร้างรายการ',form)
 let previous,id
 submit(form,data=>{
   data.receiver_id=+data.receiver_id
   if(previous!==JSON.stringify(data)){previous=JSON.stringify(data);id=uuid()}
   const confirm=el('form','stack',small(state.user.agency_name+' · '+state.user.display_name),
    div('ส่งถึง ',form.receiver_id.selectedOptions[0].text),div('วันเข้าติดต่อ ',date(data.visit_date)),
    div('ชื่อผู้ขอ ',data.applicant),div('เรื่อง ',data.subject),div('หมายเหตุ ',data.note||'–'),
    btn('ยืนยันส่งเรื่อง',null,'btn primary'),btn('กลับไปแก้ไข',()=>check.close()))
   const check=modal('ตรวจสอบก่อนส่ง',confirm)
   submit(confirm,async()=>{
     const ticket=await api('tickets.create',{...data,request_id:id})
     check.close()
     dialog.close()
     notify('ส่งเรื่องแล้ว '+ticket.case_number)
     await openChat(ticket.id)
     await state.refresh()
   })
 })
}

async function reports(body){
 const area=div()
 let params={},seq=0
 const download=btn('ส่งออก CSV',async()=>{
   const csv=await api('reports.csv',params)
   const a=el('a')
   a.href=URL.createObjectURL(new Blob([csv],{type:'text/csv;charset=utf-8'}))
   a.download='DOL-MOU.csv'
   a.click()
   setTimeout(()=>URL.revokeObjectURL(a.href),1000)
 })
 const form=submit(el('form','filters panel',...dateFields(),btn('ดูรายงาน',null,'btn primary'),download),data=>load(clean(data)))
 async function load(query,background=false){
   const n=++seq
   if(!background){
     params=query
     download.disabled=true
     area.replaceChildren()
   }
   const stats=await api('reports.summary',query,background)
   if(n!==seq||!body.isConnected)return
   download.disabled=false
   const rating=s=>'ความพึงพอใจ '+(s.rating_average??'–')+' / 5 จาก '+s.rating_count+' คะแนนประเมิน'
   area.replaceChildren(el('div','metrics',...metrics(stats)),el('div','panel',rating(stats)))
   if(stats.by_receiver){
     const list=div()
     area.append(el('section','panel',el('h2','','แยกตามหน่วยงานปลายทาง'),list))
     pages(list,stats.by_receiver,r=>el('article','record',div(el('strong','',r.receiver_name),small(rating(r)),div('ทั้งหมด '+r.total+' · '+Object.entries(statuses).map(([key,title])=>title+' '+r[key]).join(' · ')))))
   }
 }
 body.replaceChildren(form,area)
 state.refresh=()=>load(params,true)
 await load({})
}

function guide(body,admin){
 const tips=admin?[
 ['หน่วยงาน','ตรวจสอบรหัส ประเภท อำเภอ และอีเมลกับหน่วยงานก่อนเปิดใช้ ยืนยันเฉพาะที่อยู่ที่ตรวจสอบแล้ว','admin-agencies.png'],
 ['บัญชีผู้ใช้','สร้างบัญชีรายบุคคล ส่งรหัสผ่านชั่วคราวให้เจ้าของผ่านช่องทางปลอดภัย หากลืมรหัสผ่าน ให้ตรวจตัวตนก่อนรีเซ็ต','admin-users.png'],
 ['รหัสเชิญ','เลือกประเภทหน่วยงาน (เทศบาล อบต. หรือสำนักงานที่ดิน) แล้วกดออกรหัสเชิญ จากนั้นกดปุ่มคัดลอกส่งให้เจ้าหน้าที่ใช้สมัครภายใน 7 วัน','admin-invites.png'],
 ['ติดตามระบบ','ตรวจดูประวัติการจัดการและคิวอีเมลที่รอลองใหม่หรือล้มเหลว ติดต่อผู้ดูแลเซิร์ฟเวอร์หากพบปัญหา','admin-monitor.png']
 ]:[
 ['ส่งเรื่อง','สำนักงานที่ดินกดปุ่มสร้างรายการ ระบุปลายทาง วันเข้าติดต่อ ชื่อผู้ขอและเรื่อง ตรวจสอบข้อมูลแล้วกดยืนยันส่งเรื่อง','staff-create.png'],
 ['รับเรื่อง','คลิกรายการที่ต้องการเพื่อเปิดดูรายละเอียดและเริ่มดำเนินการ','staff-receive.png'],
 ['สนทนา แจ้งปัญหา และปิดงาน','กดรับเรื่อง แจ้งปัญหา หรือดำเนินการเสร็จสิ้นจากแถบปุ่มด้านบน และพิมพ์ข้อความโต้ตอบกับอีกฝ่ายได้ทันทีในช่องแชทด้านล่าง','staff-chat.png'],
 ['รายงาน','เลือกช่วงวันเข้าติดต่อแล้วกดดูรายงาน จากนั้นกดส่งออก CSV เพื่อเก็บข้อมูลสรุป','staff-reports.png'],
 ['ข้อมูลส่วนตัวและเปลี่ยนอีเมล','กดเมนูข้อมูลส่วนตัวที่แถบซ้ายเพื่อแก้ไขชื่อ-นามสกุล หรือเปลี่ยนอีเมลรับแจ้งเตือนโดยยืนยันรหัส OTP 6 หลัก','staff-profile.png']
 ]
 body.replaceChildren(el('section','panel',...tips.map(([title,text,img],i)=>{
   const pic=Object.assign(el('img','guide-shot'),{src:'public/assets/guide/'+img,alt:title,loading:'lazy'})
   return el('article','record',div(el('h2','',i+1+'. '+title),div(text),pic))
 }),small('ใช้ข้อความเท่านั้น หลีกเลี่ยงข้อมูลส่วนบุคคลที่ไม่จำเป็น (ระบบล้างชื่อผู้ขอเป็น xxxx อัตโนมัติหลังปิดงาน 7 วัน) และออกจากระบบทุกครั้งหลังใช้งาน')))
}

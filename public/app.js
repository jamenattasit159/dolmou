import { $,icon,api,state,notify,btn,el,div,field,select,submit,modal,small,date,pages,statuses,pill,uuid } from './ui.js'
const auth=$('#auth')
for(const node of document.querySelectorAll('[data-icon]'))node.replaceWith(icon(node.dataset.icon))
$('#eye').onclick=()=>{
 const visible=auth.password.type==='password'
 auth.password.type=visible?'text':'password'
 $('#eye').ariaPressed=String(visible)
 $('#eye').replaceChildren(icon(visible?'hide':'eye'))
}
auth.onsubmit=async event=>{
 event.preventDefault()
 auth.querySelector('.btn').disabled=true
 try{session(await api('login',Object.fromEntries(new FormData(auth))))}
 catch(error){auth.querySelector('[role=alert]').textContent=error.message}
 finally{auth.querySelector('.btn').disabled=false}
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
 auth.querySelector('.btn').disabled=!state.csrf
 $('#app').replaceChildren()
 $('#login').hidden=!!state.user
 $('#app').hidden=!state.user
 if(state.user)dashboard()
}
init()
import {pushControl} from './push.js'
import {openChat,watch} from './chat.js?v=2'
import {adminPage} from './admin.js?v=2'

function passwordForm(){
 return submit(el('form','stack',
  field('current_password','รหัสผ่านเดิม','password',{autocomplete:'current-password'}),
  field('password','รหัสผ่านใหม่','password',{minLength:12,autocomplete:'new-password'}),
  small('อย่างน้อย 12 ตัวอักษร และไม่เกิน 72 ไบต์'),
  field('confirm','ยืนยันรหัสผ่านใหม่','password',{autocomplete:'new-password'}),
  btn('บันทึกรหัสผ่าน',null,'btn primary')),async data=>{
    if(data.password!==data.confirm)throw new Error('รหัสผ่านใหม่ไม่ตรงกัน')
    delete data.confirm
    session(await api('password',data))
    notify('เปลี่ยนรหัสผ่านแล้ว')
 })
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
 const menu=admin?{users:['บัญชีผู้ใช้','user'],agencies:['หน่วยงาน','agency'],mail:['คิวอีเมล','mail'],audit:['ประวัติการจัดการ','report']}:
 {tickets:[sender?'รายการส่ง':'รายการรับ','inbox'],reports:['รายงาน','report']}
 menu.guide=['คู่มือการใช้งาน','book']
 const nav=el('nav'),content=el('main','content'),crumb=el('span')
 const seal=Object.assign(el('img'),{src:'public/assets/seal.png',alt:'กรมที่ดิน'})
 const sidebar=el('aside','',el('div','brand',seal,div('DOL MOU',small('ระบบแจ้งข้อมูลล่วงหน้า'))),nav,
  el('div','account',small(user.agency_name||'ผู้ดูแลระบบ'),el('strong','',user.display_name),
   admin?'':pushControl(),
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
 for(const [key,[label,symbol]] of Object.entries(menu)){
   const item=btn(label,()=>go(key),'navitem',symbol)
   item.dataset.key=key
   nav.append(item)
 }
 go(Object.keys(menu)[0])
 if(admin)return
 const stop=watch()
 const openLink=()=>{
   const match=location.hash.match(/^#ticket-(\d+)$/)
   if(match)openChat(+match[1]).catch(e=>notify(e.message))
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
async function tickets(heading,body,sender){
 const destinations=sender?await api('tickets.destinations'):[]
 if(!body.isConnected)return
 const options=destinations.map(a=>[a.id,a.name+' · '+a.district])
 const summary=el('div','metrics'),list=div(),result=el('h2')
 let page=0,seq=0,params={}
 const filters=el('form','filters',
  field('q','ค้นหารายการ','search',{placeholder:'เลขเรื่อง ชื่อผู้ขอ หรือเรื่อง',required:false,maxLength:500}),
  select('status','สถานะ',[['','ทุกสถานะ'],...Object.entries(statuses)],false),
  ...dateFields(),
  sender?select('receiver_id','ปลายทาง',[['','ทุกหน่วยงาน'],...options],false):'',
  btn('ค้นหา',null,'btn primary','search'),btn('ล้างค่า',()=>{filters.reset();filters.requestSubmit()}))
 submit(filters,async data=>{
  params=clean(data)
  if(params.receiver_id)params.receiver_id=+params.receiver_id
  page=0
  await load()
 })
 if(sender)heading.append(btn('สร้างรายการ',()=>create(options),'btn primary','plus'))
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
 const form=el('form','stack',small(state.user.agency_name+' · '+state.user.display_name),
   select('receiver_id','หน่วยงานปลายทาง',[['','เลือกหน่วยงาน'],...options]),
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
 ['หน่วยงาน','ตรวจสอบรหัส ประเภท อำเภอ และอีเมลกับหน่วยงานก่อนเปิดใช้ ยืนยันเฉพาะที่อยู่ที่ตรวจสอบแล้ว'],
 ['บัญชีผู้ใช้','สร้างบัญชีรายบุคคล ส่งรหัสผ่านชั่วคราวให้เจ้าของผ่านช่องทางปลอดภัย หากลืมรหัสผ่าน ให้ตรวจตัวตนก่อนรีเซ็ต'],
 ['ติดตามระบบ','ตรวจดูประวัติการจัดการและคิวอีเมลที่รอลองใหม่หรือล้มเหลว ติดต่อผู้ดูแลเซิร์ฟเวอร์หากพบปัญหา']
 ]:[
 ['ส่งเรื่อง','สำนักงานที่ดินเลือกสร้างรายการ ระบุปลายทาง วันเข้าติดต่อ ชื่อผู้ขอและเรื่อง ตรวจสอบข้อมูลแล้วกดยืนยันส่งเรื่อง'],
 ['รับเรื่อง','เปิดรายการเพื่อดูรายละเอียดและสนทนา เจ้าหน้าที่ปลายทางต้องกดรับเรื่องเพื่อเริ่มดำเนินการ'],
 ['แจ้งปัญหา','กดแจ้งปัญหาและระบุสาเหตุ ทั้งสองฝ่ายพิมพ์ตอบได้โดยสถานะคงเดิม เมื่อแก้ไขแล้วให้ปลายทางกดแก้ไขปัญหาแล้ว'],
 ['ปิดงาน','เมื่อประชาชนรับเอกสารแล้ว ปลายทางกดดำเนินการเสร็จสิ้น ยืนยันการรับเอกสารและประเมินความพึงพอใจได้ครั้งเดียว'],
 ['รายงาน','เลือกช่วงวันเข้าติดต่อแล้วกดดูรายงาน จากนั้นส่งออก CSV เพื่อเก็บข้อมูลสรุป']
 ]
 body.replaceChildren(el('section','panel',...tips.map(([title,text],i)=>el('article','record',div(el('h2','',i+1+'. '+title),text))),small('ใช้ข้อความเท่านั้น หลีกเลี่ยงข้อมูลส่วนบุคคลที่ไม่จำเป็น และออกจากระบบทุกครั้งหลังใช้งาน')))
}

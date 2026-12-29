import {api,state,notify,btn,el,div,field,select,submit,modal,small,date,pages} from './ui.js?v=3'

const roles={sender:'ผู้ส่ง',receiver:'ผู้รับ',admin:'ผู้ดูแลระบบ'}
const staffRoles=[['sender','ผู้ส่ง'],['receiver','ผู้รับ']]
const types={district:'อำเภอ',municipality:'เทศบาล',sao:'องค์การบริหารส่วนตำบล',other:'หน่วยงานอื่น',land:'สำนักงานที่ดิน'}
const districts=['เมืองอ่างทอง','ไชโย','ป่าโมก','โพธิ์ทอง','แสวงหา','วิเศษชัยชาญ','สามโก้']
const audit={login:'เข้าสู่ระบบ',logout:'ออกจากระบบ',register:'สมัครใช้งานหน่วยงาน',password:'เปลี่ยนรหัสผ่าน','profile.update':'แก้ไขข้อมูลส่วนตัว','profile.email':'เปลี่ยนอีเมล',bootstrap:'สร้างผู้ดูแลระบบ','admin.createUser':'เพิ่มบัญชี','admin.editStaff':'แก้ไขบัญชีเจ้าหน้าที่','admin.suspend':'ระงับบัญชี','admin.activate':'เปิดใช้บัญชี','admin.reset':'รีเซ็ตรหัสผ่าน','admin.saveAgency':'บันทึกหน่วยงาน','admin.issueInvite':'ออกรหัสเชิญ','admin.revokeInvite':'ยกเลิกรหัสเชิญ','admin.unlock':'ปลดล็อกบัญชี'}
function check(name,label,checked){
 return el('label','check',Object.assign(el('input','checkbox'),{name,checked:!!checked,type:'checkbox'}),label)
}
function copyBox(value){
 const button=btn('คัดลอก',async()=>{
   try{await navigator.clipboard.writeText(value)}
   catch{
     const area=Object.assign(el('textarea'),{value,readOnly:true})
     area.style.position='fixed'
     area.style.opacity='0'
     document.body.append(area)
     area.select()
     document.execCommand('copy')
     area.remove()
   }
   button.textContent='Copied'
   button.classList.add('copied')
   notify('Copied')
   setTimeout(()=>{button.textContent='คัดลอก';button.classList.remove('copied')},2000)
 },'btn copy-btn')
 return el('div','copy-row',el('code','',value),button)
}
function reveal(name,password){
 const dialog=modal('รหัสผ่านชั่วคราว',el('section','stack',div('บัญชี ',name),copyBox(password),
 small('รหัสผ่านจะแสดงเพียงครั้งนี้ ส่งให้เจ้าของบัญชีผ่านช่องทางที่ปลอดภัย'),btn('รับทราบ',()=>dialog.close(),'btn primary')))
}
export async function adminPage(key,heading,body){
 let agencies=[],records=[],page=0
 const list=div(),query=field('query','ค้นหา','search',{required:false,placeholder:'พิมพ์เพื่อค้นหา'})
 const search=query.lastChild
 search.oninput=()=>{page=0;render()}
 body.replaceChildren(el('section','panel',query,list))
 async function load(){
   records=await api('admin.'+key)
   if(key==='users'||key==='invitations')agencies=await api('admin.agencies')
   render()
 }
 function render(){
   const q=search.value.toLowerCase()
   const matches=records.filter(r=>[...Object.values(r),roles[r.agency_role||r.role],agencyName(r.agency),audit[r.action]].join(' ').toLowerCase().includes(q))
   page=pages(list,matches,record,page)
 }
 const agencyName=id=>agencies.find(a=>a.id===id)?.name
 function record(r){
   const row=el('article','record')
   if(key==='users'){
     row.append(div(el('strong','',r.display_name+' · '+r.username),small('#'+r.id+' · '+roles[r.role]+' · '+(agencyName(r.agency)||'ส่วนกลาง')),small((r.email||'ยังไม่ระบุอีเมล')+(r.email&&r.email_verified?' · ยืนยันแล้ว':'')),small((r.active?'เปิดใช้':'ระงับ')+(r.must_change?' · รอเปลี่ยนรหัสผ่าน':''))))
     if(r.id!==state.user.id)row.append(el('div','actions',r.locked&&r.role!=='admin'?btn('ปลดล็อกบัญชี',async()=>{await api('admin.unlock',{id:r.id});notify('ปลดล็อกบัญชีแล้ว ข้อจำกัดของ IP ยังมีผล');await load()}):'',r.role==='admin'?'':btn('แก้ไข',()=>create(r)),btn('รีเซ็ตรหัสผ่าน',()=>update(r,true)),btn(r.active?'ระงับ':'เปิดใช้',()=>update(r,false))))
   }
   if(key==='agencies')row.append(div(el('strong','',r.name+' · '+roles[r.agency_role]),small('#'+r.id+' · '+r.code+' · '+(types[r.type]||r.type)+(r.district?' · '+r.district:'')+' · '+(r.active?'เปิดใช้':'ระงับ')),
     small((r.email||'ไม่มีอีเมล')+(r.email_verified?' · ยืนยันแล้ว':' · ยังไม่ยืนยัน'))),btn('แก้ไข',()=>edit(r)))
   if(key==='invitations'){
     const status=r.used_at?'ใช้แล้ว':r.revoked_at?'ยกเลิกแล้ว':r.expired?'หมดอายุ':'รอใช้งาน'
     const label=r.name?r.name+' ('+(types[r.agency_type]||r.agency_type)+')':(types[r.agency_type]||r.agency_type)
     row.append(div(el('strong','',label),small('#'+r.id+' · '+status+' · หมดอายุ '+date(r.expires_at))))
     if(status==='รอใช้งาน')row.append(btn('ยกเลิกรหัส',async()=>{
       if(!confirm('ยกเลิกรหัสเชิญ #'+r.id+' ('+label+') หรือไม่'))return
       await api('admin.revokeInvite',{id:r.id})
       await load()
     }))
   }
   if(key==='mail')row.append(div(el('strong','',r.agency_name),small(date(r.created_at)+' · ส่งแล้ว '+r.attempts+' ครั้ง'),r.state==='retry'?'ลองใหม่ '+date(r.available_at):'ส่งไม่สำเร็จ'))
   if(key==='audit')row.append(div(el('strong','',audit[r.action]||r.action),small(date(r.created_at)+' · ผู้ใช้ #'+r.user_id+' · เป้าหมาย #'+r.target_id)))
   return row
 }
 function update(r,reset){
   const title=reset?'รีเซ็ตรหัสผ่าน':r.active?'ระงับบัญชี':'เปิดใช้บัญชี'
   const form=el('form','stack',div(r.display_name+' · '+r.username),btn('ยืนยัน',null,'btn primary'))
   const dialog=modal(title,form)
   submit(form,async()=>{
     const result=reset?await api('admin.reset',{id:r.id}):await api('admin.setUserActive',{id:r.id,active:!r.active})
     dialog.close()
     if(reset)reveal(r.username,result.password)
     await load()
   })
 }
 function create(r=null){
   const info=small('')
   const form=el('form','stack',
     select('role','ประเภทบัญชี',r?[['staff','เจ้าหน้าที่']]:[['staff','เจ้าหน้าที่'],['admin','ผู้ดูแลระบบ']]),
     select('agency','หน่วยงาน',[['','เลือกหน่วยงาน']]),info,
     field('display_name','ชื่อเจ้าหน้าที่','text',{maxLength:150}),
     field('username','ชื่อผู้ใช้','text',{maxLength:100,autocomplete:'off'}),
     r?small('หลังบันทึกต้องเข้าสู่ระบบใหม่ ประวัติเดิมยังอยู่กับหน่วยงานเดิม'):'',
     btn(r?'บันทึก':'สร้างบัญชี',null,'btn primary'))
   if(r)for(const key of ['username','display_name'])form.elements.namedItem(key).value=r[key]
   const role=form.elements.namedItem('role')
   const node=form.agency
   for(const a of agencies){
     const option=new Option(a.name+' · '+a.code+(a.active?'':' (ปิดใช้งาน)'),a.id,false,a.id===r?.agency)
     option.disabled=!a.active&&a.id!==r?.agency
     node.add(option)
   }
   function showRole(){
     node.disabled=node.parentElement.hidden=role.value==='admin'
     const office=agencies.find(a=>a.id===+node.value)
     info.textContent=node.disabled?'ผู้ดูแลระบบไม่มีสังกัด':office?
       'บทบาทตามหน่วยงาน · '+roles[office.agency_role]+(r&&r.agency!==office.id?' · ย้ายจาก '+agencyName(r.agency):''):
       agencies.some(a=>a.active)?'เลือกหน่วยงานเพื่อดูบทบาทอัตโนมัติ':'ยังไม่มีหน่วยงานเปิดใช้งาน กรุณาตรวจเมนูหน่วยงาน'
   }
   node.onchange=role.onchange=showRole
   showRole()
   const dialog=modal(r?'แก้ไขบัญชีผู้ใช้':'เพิ่มบัญชีผู้ใช้',form)
   submit(form,async data=>{
     if(r&&r.agency!==+data.agency&&!confirm('ยืนยันการย้ายจาก '+agencyName(r.agency)+' ไปยัง '+agencyName(+data.agency)+' หรือไม่'))return
     const result=await api(r?'admin.editStaff':'admin.createUser',{...data,id:r?.id,agency:+data.agency||null})
     dialog.close()
     if(r)notify('บันทึกบัญชีแล้ว')
     else reveal(data.username,result.password)
     await load()
   })
 }
 function edit(r={}){
   const warning=check('confirm_role','ยืนยันเปลี่ยนบทบาทของเจ้าหน้าที่ '+(r.staff_count||0)+' บัญชี · งานค้าง '+(r.open_count||0)+' รายการ ต้องเข้าสู่ระบบใหม่',false)
   const form=el('form','stack',field('code','รหัสหน่วยงาน','text',{maxLength:64}),field('name','ชื่อหน่วยงาน','text',{maxLength:255}),
    select('agency_role','บทบาทหน่วยงาน',[['','เลือกผู้ส่งหรือผู้รับ'],...staffRoles]),warning,
    select('type','ประเภท',Object.entries(types)),
    select('district','อำเภอ',[['','ไม่ระบุ'],...districts.map(d=>[d,d])],false),field('email','อีเมล','email',{required:false,maxLength:254}),
    check('email_verified','ตรวจสอบอีเมลกับหน่วยงานแล้ว',r.email_verified),check('active','เปิดใช้งาน',r.active??true),
    btn('บันทึก',null,'btn primary'))
   for(const name of ['code','name','agency_role','type','district','email'])if(r[name]!=null)form.elements.namedItem(name).value=r[name]
   form.agency_role.onchange=()=>{
     warning.hidden=!r.id||form.agency_role.value===r.agency_role
     form.confirm_role.checked=false
     form.confirm_role.required=!warning.hidden
   }
   form.agency_role.onchange()
   form.email.oninput=()=>form.email_verified.checked=false
   const dialog=modal(r.id?'แก้ไขหน่วยงาน':'เพิ่มหน่วยงาน',form)
   submit(form,async data=>{
     await api('admin.saveAgency',{...data,id:r.id,previous_role:r.agency_role,email_verified:!!data.email_verified,active:!!data.active})
     dialog.close()
     await load()
   })
 }
 async function inviteCodeModal(){
   const officeType=select('agency_type','ประเภทหน่วยงาน',[['','เลือกประเภทหน่วยงาน'],['municipality','เทศบาล (ผู้รับ)'],['sao','องค์การบริหารส่วนตำบล (ผู้รับ)'],['land','สำนักงานที่ดิน (ผู้ส่ง)']])
   const node=officeType.lastChild
   const info=small('คำเชิญใช้ได้ครั้งเดียวภายใน 7 วัน ผู้สมัครจะกรอกชื่อหน่วยงานเองตอนลงทะเบียน')
   const form=el('form','stack',officeType,info,btn('ออกรหัสเชิญ',null,'btn primary'))
   const dialog=modal('ออกรหัสเชิญ',form)
   submit(form,async({agency_type})=>{
     const result=await api('admin.issueInvite',{agency_type})
     dialog.close()
     const done=modal('รหัสเชิญ #'+result.id,el('div','stack',div(node.selectedOptions[0].text),copyBox(result.code),
       small('แสดงเพียงครั้งเดียว ใช้สมัครได้หนึ่งบัญชีภายใน 7 วัน ส่งให้เจ้าหน้าที่ของหน่วยงานประเภทนี้เท่านั้น'),
       btn('รับทราบ',()=>done.close(),'btn primary')))
     await load()
   })
 }
 if(key==='invitations')heading.append(btn('ออกรหัสเชิญ',inviteCodeModal,'btn primary','plus'))
 if(key==='agencies')heading.append(btn('เพิ่มหน่วยงาน',()=>edit(),'btn primary','plus'))
 if(key==='users')heading.append(btn('เพิ่มบัญชี',()=>create(),'btn primary','plus'))
 heading.append(btn('รีเฟรช',load))
 await load()
}

const paths = {
 user:'M16 8a4 4 0 1 1-8 0 4 4 0 1 1 8 0 M4 21v-2q0-4 5-4h6q5 0 5 4v2',
 lock:'M5 10h14v11H5z M8 10V7a4 4 0 1 1 8 0v3 M12 15v2',
 eye:'M2 12Q12-4 22 12Q12 28 2 12 M15 12a3 3 0 1 1-6 0 3 3 0 1 1 6 0',
 hide:'M3 3l18 18M9 5q8-2 13 7l-3 4M5 7l-3 5q5 9 14 7',
 arrow:'M3 12h17m-7-7 7 7-7 7',
 shield:'M12 2l8 3v6q0 7-8 11-8-4-8-11V5z M8 12l3 3 5-6',
 inbox:'M2 13l4-9h12l4 9v7H2z M2 13h6l2 3h4l2-3h6',
 report:'M4 3v18h17 M9 16V9m5 7V5m5 11v-4',
 book:'M12 6Q8 3 2 5v14q6-2 10 1 4-3 10-1V5q-6-2-10 1v14',
 plus:'M12 4v16M4 12h16',close:'M5 5l14 14M5 19L19 5',menu:'M3 5h18M3 12h18M3 19h18',
 send:'M2 3l20 9-20 9 4-9zM6 12h16', chevron:'M9 5l7 7-7 7',
 search:'M17 10a7 7 0 1 1-14 0 7 7 0 1 1 14 0 M15 15l6 6',
 logout:'M10 4H4v16h6M9 12h12m-5-5 5 5-5 5',
 agency:'M2 9l10-6 10 6zM5 12v6m5-6v6m4-6v6m5-6v6M2 21h20',
 mail:'M2 5h20v14H2zM2 5l10 8L22 5',
 bell:'M18 8a6 6 0 1 0-12 0c0 7-3 9-3 9h18s-3-2-3-9 M13.7 21a2 2 0 0 1-3.4 0',
}
export function icon(name) {
 const svg=document.createElementNS('http://www.w3.org/2000/svg','svg')
 svg.setAttribute('viewBox','0 0 24 24')
 svg.setAttribute('aria-hidden','true')
 const path=document.createElementNS(svg.namespaceURI,'path')
 for(const [key,value] of Object.entries({d:paths[name],fill:'none',stroke:'currentColor','stroke-width':1.8,'stroke-linejoin':'round','stroke-linecap':'round'})) path.setAttribute(key,value)
 svg.append(path)
 return svg
}
export const $=selector=>document.querySelector(selector)
export const el=(tag,cls='',...children)=>{
 const node=document.createElement(tag)
 node.className=cls
 node.append(...children)
 return node
}
export const div=(...items)=>el('div','',...items)
export const small=text=>el('small','',text)
export const state={epoch:0}
export const statuses={pending:'รอรับเรื่อง',processing:'กำลังดำเนินการ',blocked:'ติดปัญหา',closed:'ดำเนินการเสร็จสิ้น'}
export const pill=key=>el('span','pill '+key,statuses[key])
export const date=value=>new Date(value.length===10?value+'T00:00:00+07:00':value.replace(' ','T')+'Z').toLocaleString('th-TH',{timeZone:'Asia/Bangkok',dateStyle:'medium',timeStyle:value.length===10?undefined:'short'})
export const uuid=()=>crypto.randomUUID()
let noticeTimer
export function notify(text){
 clearTimeout(noticeTimer)
 $('#notice').textContent=text
 noticeTimer=setTimeout(()=>$('#notice').textContent='',4500)
}
export async function api(action,payload={},background=false){
 const epoch=state.epoch
 let response,data
 try {
   response=await fetch('public/api.php?action='+action,{
    method:action==='session'?'GET':'POST',body:action==='session'?null:JSON.stringify(payload),
    headers:{'Content-Type':'application/json','X-CSRF-Token':state.csrf||'','X-MOU-Background':background?'1':'0'},
    signal:AbortSignal.timeout(20000)
   })
   data=await response.json()
 }catch{throw new Error('เชื่อมต่อไม่ได้ กรุณาลองใหม่')}
 if(epoch!==state.epoch) throw new Error('')
 if(!response.ok){
    if((response.status===401&&action!=='login')||data.error==='กรุณาโหลดหน้าใหม่') state.expire()
    throw Object.assign(new Error(data.error),{status:response.status})
 }
 return data.data
}
export const btn=(text,action,cls='btn',symbol)=>{
 const b=el('button',cls,...(symbol?[icon(symbol)]:[]),text)
 b.type=action?'button':'submit'
 if(action) b.onclick=async()=>{
   if(b.ariaBusy==='true')return
   b.ariaBusy='true'
   try{await action(b)}catch(error){if(error.message) notify(error.message)}
   finally{b.ariaBusy='false'}
 }
 return b
}
export function field(name,title,type='text',attrs={}){
 const node=type==='textarea'?el('textarea','textarea'):el('input','input')
 if(type!=='textarea')node.type=type
 Object.assign(node,{name,required:true,...attrs})
 if(type!=='password')return el('label','',title,node)
 const toggle=el('button','eye-btn',icon('eye'))
 toggle.type='button'
 toggle.ariaLabel='แสดงรหัสผ่าน'
 toggle.ariaPressed='false'
 toggle.onclick=()=>{
   const visible=node.type==='password'
   node.type=visible?'text':'password'
   toggle.ariaLabel=visible?'ซ่อนรหัสผ่าน':'แสดงรหัสผ่าน'
   toggle.ariaPressed=String(visible)
   toggle.replaceChildren(icon(visible?'hide':'eye'))
 }
 return el('label','',title,el('span','password-field',node,toggle))
}
export function select(name,title,options,required=true){
 const node=Object.assign(el('select','select'),{name,required})
 for(const [id,label] of options) node.add(new Option(label,id))
 return el('label','',title,node)
}
export function submit(form,action){
 const error=el('div')
 error.role='alert'
 form.prepend(error)
 form.onsubmit=async event=>{
   event.preventDefault()
   const button=form.querySelector('[type=submit]')
   if(button.disabled)return
   button.disabled=true
   error.textContent=''
   try{await action(Object.fromEntries(new FormData(form)))}
   catch(e){error.textContent=e.message; error.scrollIntoView({block:'nearest'})}
   finally{button.disabled=false}
 }
 return form
}
export function modal(title,body,cls=''){
 const close=btn('',()=>dialog.close(),'icon-btn','close')
 close.ariaLabel='ปิด'
 const dialog=el('dialog',cls,el('header','row',el('h2','',title),close),body)
 dialog.ariaLabel=title
 dialog.onclose=()=>dialog.remove()
 if(cls.includes('drawer')){
   dialog.addEventListener('click',e=>{
     const r=dialog.getBoundingClientRect()
     if(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom)dialog.close()
   })
 }
 document.body.append(dialog)
 dialog.showModal()
 return dialog
}
export function pages(root,items,render,page=0,onPage){
 page=Math.max(0,Math.min(page,Math.ceil(items.length/15)-1))
 root.replaceChildren(...items.slice(page*15,page*15+15).map(render))
 if(!items.length) root.append(el('p','empty','ไม่พบรายการ'))
 if(items.length>15) {
   const move=n=>()=>{
     const next=pages(root,items,render,page+n,onPage)
     onPage?.(next)
     root.scrollIntoView()
     root.querySelector('button')?.focus({preventScroll:true})
   }
   root.append(el('div','pager',page?btn('ก่อนหน้า',move(-1)):'','หน้า '+(page+1)+' / '+Math.ceil(items.length/15),items.length>(page+1)*15?btn('ถัดไป',move(1)):''))
 }
 return page
}

import {$,api,state,notify,btn,el,div,field,select,submit,modal,small,date,statuses,pill,uuid} from './ui.js?v=3'

let chat=null
const drafts=new Map()
export function watch(){
 let cursor=0,source,stopped=false,busy=false,timer,initial=true
 const changed=new Set()
 async function refresh(){
   if(stopped)return
   try{
     const id=chat?.id
     if(changed.size){
       if(!changed.has(id)||changed.size>1)notify('มีการอัปเดตรายการ')
       changed.clear()
     }
     await Promise.all([state.refresh(),state.syncBadge?.(),chat?.load(true)])
   }catch{
     if(!stopped)timer=setTimeout(refresh,5000)
   }
 }
 function receive(event){
   if(stopped||event.id<=cursor)return
   cursor=event.id
   if(!initial){
     if(event.incoming)state.showIncoming?.(event)
     changed.add(event.ticket_id)
     clearTimeout(timer)
     timer=setTimeout(refresh,150)
   }
 }
 async function poll(){
   if(stopped||busy)return
   busy=true
   try{
     let batch
     do{
       batch=await api('events.list',{cursor},true)
       batch.forEach(receive)
     }while(!stopped&&batch.length===100)
     if(initial&&!stopped){
       initial=false
       refresh()
       if(window.EventSource){
         source=new EventSource('public/events.php?cursor='+cursor)
         source.onmessage=e=>receive(JSON.parse(e.data))
         source.onerror=poll
       }
     }
   }catch{
     if(!stopped)notify('กำลังเชื่อมต่อใหม่…')
   }finally{busy=false}
 }
 poll()
 const interval=setInterval(poll,5000)
 window.addEventListener('online',poll)
 return ()=>{
   stopped=true
   clearInterval(interval)
   clearTimeout(timer)
   window.removeEventListener('online',poll)
   source?.close()
   chat?.dispose()
   chat=null
   drafts.clear()
 }
}

export async function openChat(id){
 if(chat?.id===id)return
 const first=await api('tickets.get',{id})
 chat?.dialog.close()
 chat?.dispose()
 const back=document.activeElement
 const info=div(),actions=el('div','actions'),thread=el('div','thread'),feedback=div()
 feedback.role='alert'
 thread.role='log'
 thread.tabIndex=0
 const draft=drafts.get(id)||{text:'',revision:0}
 drafts.set(id,draft)
 const text=Object.assign(el('textarea','textarea'),{placeholder:'พิมพ์ข้อความ…',ariaLabel:'ข้อความ',maxLength:4000,rows:2,required:true,value:draft.text})
 text.oninput=()=>{
   draft.text=text.value
   draft.revision++
   if(draft.error){draft.error='';syncSend()}
 }
 const send=btn('ส่ง',null,'btn primary','send')
 const composer=el('form','composer',text,send)
 const body=el('section','conversation',info,actions,thread,feedback,composer)
 const dialog=modal(first.case_number,body,'drawer')
 const receiver=state.user.role==='receiver'
 let seq=0,last=null
 const dispose=()=>document.removeEventListener('visibilitychange',visible)
 chat={id,load,dispose,dialog,syncSend}
 syncSend()
 dialog.addEventListener('close',()=>{
   dispose()
   if(chat?.dialog!==dialog)return
   chat=null
   if(location.hash.startsWith('#ticket-'))history.replaceState(null,'',location.pathname)
   const focus=$('[data-ticket="'+id+'"]')||(back.isConnected?back:null)||$('nav button')
   focus?.focus({preventScroll:true})
 })
 const visible=()=>{if(!document.hidden)load(true).catch(e=>feedback.textContent=e.message)}
 document.addEventListener('visibilitychange',visible)
 async function load(background=false){
   const n=++seq
   const ticket=await api('tickets.get',{id},background)
   if(n===seq&&dialog.open)render(ticket)
 }
 async function command(route,payload){
   try{await api(route,payload)}
   catch(e){
     if(e.status===409){
       await load(true)
       feedback.textContent='มีการเปลี่ยนแปลงแล้ว โปรดตรวจสอบข้อมูลล่าสุด'
     }
     throw e
   }
   await Promise.all([load(true),state.refresh()])
 }
 function transition(t,action,title){
   let previous,request_id
   const form=el('form','stack',div(t.case_number+' · '+t.subject))
   if(action==='block')form.append(field('message','รายละเอียดปัญหา','textarea',{maxLength:4000}))
   if(action==='close')form.append(el('label','check',Object.assign(el('input','checkbox'),{type:'checkbox',required:true}),'ประชาชนรับเอกสารแล้ว'))
   form.append(btn('ยืนยัน'+title,null,'btn primary'))
   const confirm=modal(title,form)
   submit(form,async data=>{
     if(!request_id||previous!==data.message){request_id=uuid();previous=data.message}
     if(action==='close')data.received=true
     try{
       await command('tickets.transition',{id,version:t.version,request_id,action,...data})
       confirm.close()
     }catch(e){if(e.status===409)confirm.close();throw e}
   })
 }
 function controls(t){
   const action=(key,title,style='btn primary')=>btn(title,()=>transition(t,key,title),style)
   actions.replaceChildren()
   if(!receiver)return
   if(t.status==='pending')actions.append(action('accept','รับเรื่อง'))
   if(t.status==='processing')actions.append(action('block','แจ้งปัญหา','btn warning'),action('close',statuses.closed))
   if(t.status==='blocked')actions.append(action('resolve','แก้ไขปัญหาแล้ว'))
   if(t.status==='closed'){
     let score,request_id
     actions.append(t.rated?small('ประเมินความพึงพอใจแล้ว'):
       submit(el('form','actions',select('score','ความพึงพอใจ',[['','เลือกคะแนน'],...[5,4,3,2,1].map(n=>[n,n+' / 5'])]),btn('ส่งคะแนน',null,'btn primary')),async data=>{
         if(score!==+data.score){score=+data.score;request_id=uuid()}
         await command('tickets.rate',{id,score,request_id})
       }))
   }
 }
 function render(t){
   if(last?.version!==t.version||last?.rated!==t.rated){
     const history=el('details','',el('summary','','รายละเอียดและประวัติ'),
       div('ผู้ส่ง ',t.creator_name),div('หมายเหตุ ',t.note||'–'),
       ...t.history.map(h=>small(date(h.created_at)+' · '+statuses[h.status]+' · '+h.display_name+' · '+h.agency_name)))
     info.replaceChildren(el('div','row',pill(t.status),small('เข้าติดต่อ '+date(t.visit_date))),
       el('strong','',t.subject),div('ผู้ขอ ',t.applicant),small(t.sender_name+' → '+t.receiver_name),history)
     controls(t)
     composer.hidden=t.status==='closed'
     if(composer.hidden)feedback.textContent='ปิดงานแล้ว อ่านย้อนหลังได้เท่านั้น'
   }
   if(last?.messages.length!==t.messages.length){
     const bottom=thread.scrollHeight-thread.scrollTop-thread.clientHeight<70
     if(!last&&!t.messages.length)thread.append(el('p','empty','ยังไม่มีข้อความ'))
     if(!last?.messages.length&&t.messages.length)thread.replaceChildren()
     for(const m of t.messages.slice(last?.messages.length||0)){
       const own=m.user_id===state.user.id
       const body=el('p')
       body.textContent=m.body
       thread.append(el('article',own?'mine':'theirs',small(m.display_name+' · '+m.agency_name+' · '+date(m.created_at)),body))
     }
     if(bottom||!last)thread.scrollTop=thread.scrollHeight
   }
   last=t
   if(t.unread&&!document.hidden&&dialog.open){
     api('chat.read',{id,message_id:t.messages.at(-1).id},true).then(()=>state.refresh()).catch(e=>feedback.textContent=e.message)
   }
 }
 function syncSend(){
   send.disabled=!!draft.pending
   text.readOnly=!!draft.pending
   text.value=draft.text
   if(composer.hidden)return
   feedback.textContent=draft.pending?'กำลังส่ง…':draft.error||''
   send.lastChild.textContent=draft.error?'ลองใหม่':'ส่ง'
 }
 composer.onsubmit=async e=>{
   e.preventDefault()
   if(draft.pending||!text.value.trim())return
   if(draft.payload?.text!==text.value)draft.payload={id,text:text.value,request_id:uuid()}
   const revision=draft.revision
   draft.pending=true
   draft.error=''
   syncSend()
   try{
     await api('chat.send',draft.payload)
     if(draft.revision===revision)draft.text=''
     draft.payload=null
     if(dialog.open)text.focus()
   }catch(e){
     draft.error='ส่งไม่สำเร็จ · '+e.message
     return
   }finally{
     draft.pending=false
     if(drafts.get(id)===draft&&chat?.id===id)chat.syncSend()
   }
   if(drafts.get(id)===draft&&chat?.id===id){
     try{await chat.load(true)}catch(e){feedback.textContent=e.message}
   }
 }
 text.onkeydown=e=>{
   if(e.key==='Enter'&&!e.shiftKey&&!e.isComposing){e.preventDefault();composer.requestSubmit()}
 }
 render(first)
}

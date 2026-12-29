import {api,btn,div,el,modal,notify,state} from './ui.js?v=2'

function keyBytes(base64){
 const raw=atob(base64.replace(/-/g,'+').replace(/_/g,'/'))
 return Uint8Array.from(raw,c=>c.charCodeAt(0))
}

export function pushControl(){
 const epoch=state.epoch
 const supported=window.isSecureContext&&'serviceWorker'in navigator&&'PushManager'in window&&'Notification'in window
 const enable=btn('เปิดการแจ้งเตือน',toggle,'navitem','bell')
 const test=btn('ทดสอบการแจ้งเตือน',sendTest,'navitem','bell')
 let device=null
 function setDevice(sub){
   device=sub
   test.hidden=!sub
   state.showIncoming=sub?event=>{
     if(epoch!==state.epoch||Notification.permission!=='granted')return
     navigator.serviceWorker.ready.then(reg=>{
       if(epoch===state.epoch&&device===sub)reg.active?.postMessage({
         type:'mou-event',id:event.id,ticket_id:event.ticket_id,public_id:event.public_id,kind:event.incoming
       })
     }).catch(()=>notify('แสดงการแจ้งเตือนไม่สำเร็จ กรุณาลองทดสอบการแจ้งเตือน'))
   }:null
   enable.lastChild.textContent=sub?'ปิดการแจ้งเตือน':'เปิดการแจ้งเตือน'
 }
 setDevice(null)

 async function sync(reg,sub,interactive){
   const {public_key}=await api('push.key',{},!interactive)
   const key=keyBytes(public_key)
   const old=sub?.options?.applicationServerKey
   if(old&&(old.byteLength!==key.length||new Uint8Array(old).some((v,i)=>v!==key[i]))){
     if(!interactive)throw new Error('กุญแจแจ้งเตือนเปลี่ยนแล้ว กรุณากดเปิดการแจ้งเตือนอีกครั้ง')
     await remove(sub)
     sub=null
   }
   if(!sub){
     sub=await reg.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:key})
   }
   if(epoch!==state.epoch)return
   const keys=sub.toJSON().keys
   await api('push.subscribe',{endpoint:sub.endpoint,p256dh:keys.p256dh,auth:keys.auth},!interactive)
   setDevice(sub)
 }
 async function remove(sub){
   await api('push.unsubscribe',{endpoint:sub.endpoint})
   setDevice(null)
   await sub.unsubscribe()
 }
 async function sendTest(){
   if(!device||epoch!==state.epoch)return
   const current=device
   enable.disabled=true
   try{
     await api('push.test',{endpoint:current.endpoint})
     notify('ส่งคำขอทดสอบแล้ว หากไม่เห็นแจ้งเตือน ให้ตรวจสิทธิ์ของระบบและโหมดห้ามรบกวน')
   }catch(e){
     if(e.status===410||e.status===404){
       setDevice(null)
       await current.unsubscribe()
     }
     throw e
   }finally{enable.disabled=false}
 }
 async function toggle(){
   if(epoch!==state.epoch)return
   if(!window.isSecureContext){
     notify('ต้องเปิดเว็บไซต์ผ่าน HTTPS หรือ localhost บนเครื่องนี้ จึงจะรับ Push ได้')
     return
   }
   if(!supported){
     notify('เบราว์เซอร์นี้ไม่รองรับ Push บน iPhone ให้เพิ่มเว็บไปยังหน้าจอโฮมแล้วเปิดจากไอคอน')
     return
   }
   test.disabled=true
   try{
     if(device){
       await remove(device)
       notify('ปิดการแจ้งเตือนแล้ว')
       return
     }
     const permission=Notification.permission==='granted'?'granted':await Notification.requestPermission()
     if(permission!=='granted'){
       notify('กรุณาอนุญาตการแจ้งเตือนในการตั้งค่าเว็บไซต์ แล้วลองอีกครั้ง')
       return
     }
     await navigator.serviceWorker.register('./sw.js',{scope:'./'})
     const reg=await navigator.serviceWorker.ready
     const sub=await reg.pushManager.getSubscription()
     if(epoch!==state.epoch)return
     await sync(reg,sub,true)
     await sendTest()
   }finally{test.disabled=false}
 }
 async function restore(){
   const reg=await navigator.serviceWorker.getRegistration('./')
   const sub=reg?.scope===new URL('./',location.href).href?await reg.pushManager.getSubscription():null
   if(epoch!==state.epoch)return
   if(sub&&Notification.permission==='granted'){
     await navigator.serviceWorker.register('./sw.js',{scope:'./'})
     if(epoch!==state.epoch)return
     await sync(reg,sub,false)
   }else if(Notification.permission==='default'&&!sessionStorage.getItem('mou_push_ask')){
     sessionStorage.setItem('mou_push_ask','1')
     const ask=modal('เปิดรับการแจ้งเตือน',el('div','stack',
       el('p','','รับแจ้งเตือนเมื่อมีรายการใหม่ เปลี่ยนสถานะ หรือมีข้อความแชท แม้ปิดหน้าเว็บแล้ว'),
       btn('อนุญาตการแจ้งเตือน',()=>{ask.close();return enable.onclick()},'btn primary','bell'),
       btn('ไว้ทีหลัง',()=>ask.close())))
   }
 }
 if(supported){
   enable.disabled=true
   restore().catch(e=>{
     if(epoch===state.epoch)notify('ตรวจสอบการแจ้งเตือนไม่สำเร็จ · '+e.message)
   }).finally(()=>{enable.disabled=false})
 }
 return div(enable,test)
}

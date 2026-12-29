import assert from 'node:assert/strict'
import {readFileSync} from 'node:fs'
import {runInNewContext} from 'node:vm'
import {pushControl} from '../public/push.js'
import {state} from '../public/ui.js'

const scope='https://example.test/mou/'
const handlers={},shown=[]
const self={
  addEventListener:(type,fn)=>{handlers[type]=fn},
  registration:{scope,async showNotification(title,opts){shown.push({title,...opts})}}
}
runInNewContext(readFileSync(new URL('../sw.js',import.meta.url),'utf8'),{self})
const pending=[]
const waitUntil=p=>pending.push(p)
const remote=data=>handlers.push({data:{json:()=>data},waitUntil})
const live=data=>handlers.message({source:{url:scope},data,waitUntil})

const device={endpoint:'https://fcm.googleapis.com/fcm/send/test',toJSON:()=>({keys:{p256dh:'key',auth:'token'}})}
const reg={scope,pushManager:{getSubscription:async()=>device},active:{postMessage:live}}
const worker={getRegistration:async()=>reg,register:async()=>reg,ready:Promise.resolve(reg)}
Object.defineProperty(globalThis,'navigator',{value:{serviceWorker:worker}})
globalThis.window={isSecureContext:true,PushManager:true,Notification:true}
globalThis.location={href:scope}
globalThis.Notification={permission:'granted'}
const node=()=>({setAttribute(){},append(...children){
  this.children=children
  this.lastChild={textContent:children.at(-1)}
}})
const notice={}
globalThis.document={createElement:node,createElementNS:node,querySelector:()=>notice}
let fail=true
globalThis.fetch=async(url,options)=>{
  const action=url.split('=')[1]
  if(action==='push.key')return Response.json({data:{public_key:'BA'}})
  if(action==='push.subscribe'&&fail)return Response.json({error:'registration failed'},{status:422})
  if(action==='push.test')assert.deepEqual(JSON.parse(options.body),{endpoint:device.endpoint})
  return Response.json({data:{}})
}
const [toggle,test]=pushControl().children
await new Promise(resolve=>setImmediate(resolve))
assert.equal(test.hidden,true)
assert.match(notice.textContent,/registration failed/)
fail=false
await toggle.onclick()
assert.equal(test.hidden,false)
assert.match(notice.textContent,/ส่งคำขอทดสอบแล้ว/)
const event={id:1,ticket_id:23,public_id:'a'.repeat(32),kind:'created'}
state.showIncoming({...event,incoming:event.kind})
await Promise.resolve()
assert.equal(shown.length,1)
remote(event)
remote({...event,id:2,kind:'message'})
live({...event,type:'mou-event',id:2,kind:'message'})
remote({...event,id:3,kind:'status'})
remote({title:'test',tag:'mou-test'})
await Promise.all(pending)
assert.equal(shown.length,4)
assert.match(shown[0].title,/รายการใหม่.*MOU-000023/)
assert.equal(shown[0].data.url,'./#ticket-'+'a'.repeat(32))
assert.match(shown[1].title,/ข้อความใหม่/)
assert.match(shown[2].title,/อัปเดตสถานะ/)
assert.equal(shown[3].title,'test')
console.log('PASS push UI and service worker')

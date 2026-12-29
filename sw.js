self.addEventListener('install', () => self.skipWaiting())
self.addEventListener('activate', event => event.waitUntil(self.clients.claim()))

// The live page and the push provider can deliver the same event in either order.
const recent=new Map()
function display(data){
  const details={
    created:['รายการใหม่','มีรายการแจ้งข้อมูลล่วงหน้าใหม่ส่งถึงหน่วยงานของท่าน'],
    status:['อัปเดตสถานะ','สถานะของรายการมีการเปลี่ยนแปลง'],
    message:['ข้อความใหม่','มีข้อความใหม่ในรายการของท่าน']
  }
  const {id,ticket_id,kind}=data
  if(Number.isSafeInteger(id)&&Number.isSafeInteger(ticket_id)&&Object.hasOwn(details,kind)){
    if(recent.has(id))return recent.get(id)
    const [label,body]=details[kind]
    const title='DOL MOU · '+label+' (MOU-'+String(ticket_id).padStart(6,'0')+')'
    const tag='mou-event-'+id
    const shown=show(title,body,tag,data.public_id?'./#ticket-'+data.public_id:'./').catch(error=>{
      recent.delete(id)
      throw error
    })
    recent.set(id,shown)
    if(recent.size>100)recent.delete(recent.keys().next().value)
    return shown
  }
  return show(data.title||'DOL MOU',data.body||'มีการอัปเดตรายการ',data.tag||'mou',data.url||'./')
}

async function show(title,body,tag,url){
  const options={body,tag,data:{url}}
  try{
    await self.registration.showNotification(title,{...options,icon:'./public/assets/seal.png',badge:'./public/assets/seal.png'})
  }catch{
    await self.registration.showNotification(title,options)
  }
}

self.addEventListener('push',event=>{
  let data
  try{data=event.data?.json()}catch{}
  event.waitUntil(display(data||{}))
})

self.addEventListener('message',event=>{
  if(event.data?.type==='mou-event'&&event.source?.url.startsWith(self.registration.scope)){
    event.waitUntil(display(event.data))
  }
})

self.addEventListener('notificationclick', event => {
  event.notification.close()
  const target = new URL(event.notification.data?.url || './', self.location.href).href
  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(list => {
      for (const client of list) {
        if (client.url.split('#')[0] === target.split('#')[0] && 'focus' in client) {
          if (client.navigate) client.navigate(target).catch(() => {})
          return client.focus()
        }
      }
      return self.clients.openWindow(target)
    })
  )
})

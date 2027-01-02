const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const test = require('node:test')
const vm = require('node:vm')

// Drive the shipped service through its public events, with a minimal DOM for the comment skin.
function thread (reverse, firstPage) {
  const target = 'post["1"]'
  const headers = [target, 'other'].map(id => ({
    getAttribute: key => key === 'data-xe-comment-count' ? id : null, textContent: '9'
  }))
  const requests = []
  const controls = {}
  const events = {}
  const list = []
  const container = {
    props: { config: { reverse, removeType: 'blind', editor: null } },
    target_id: target, urls: { index: 'index', form: 'form', destroy: 'destroy' },
    getAttribute: key => key === 'data-target_id' ? target : null
  }
  const pages = [firstPage]
  let deletion
  function $ (node) {
    if (typeof node === 'string') {
      controls[node] ||= {}
      node = controls[node]
    }
    return {
      data (key, value) { if (value !== undefined) node[key] = value; return node[key] },
      is: selector => selector === '.__xe_comment_list_item',
      on (type, selector, handler) { events[selector] = handler },
      click (handler) { node.click = handler },
      closest: () => $(node),
      text (value) { node.text = value },
      show () { node.visible = true },
      hide () { node.visible = false },
      find (selector) {
        if (selector === '.__xe_comment_list') return $(list)
        return list.filter(item => selector === `[data-id="${item.id}"]`)
      },
      prepend (item) { list.unshift(item) },
      after (item) { list.splice(list.indexOf(node) + 1, 0, item) },
      before (item) { list.splice(list.indexOf(node), 0, item) },
      remove () { list.splice(list.indexOf(node), 1) }
    }
  }
  $.extend = Object.assign
  $.each = (values, visit) => Object.keys(values).every(key => visit(key, values[key]) !== false)
  $.parseHTML = items => items
  const window = {
    jQuery: $, confirm: () => true,
    XE: {
      Utils: { eventify (obj) { obj.$$emit = () => {} } },
      $$emit () {}, Component: { timeago () {} }, Lang: { trans: key => key },
      get (url, data) {
        if (url === 'form') return Promise.resolve({ data: {} })
        requests.push(data)
        return Promise.resolve({ data: { XE_ASSET_LOAD: {}, ...pages.shift() } })
      },
      post: () => Promise.resolve({ data: { success: true, ...deletion } })
    }
  }
  const document = { querySelectorAll: selector => selector === '[data-xe-comment-count]' ? headers : [] }
  vm.runInNewContext(readFileSync(require.resolve('../assets/js/service.js'), 'utf8'), { window, document })
  let service
  window.comment.listen('loaded', function () { service = this })
  window.comment.init(container)
  const click = { preventDefault () {} }
  return {
    list, headers, requests,
    submit (row, data) {
      service.addSubmission(service.makeItems([row])[0], data)
    },
    count: () => controls['.__xe_comment_cnt'].text,
    remaining: () => controls['.__xe_comment_btn_more'].visible ? controls['.__xe_comment_remain_cnt'].text : 0,
    async more (page) {
      pages.push(page)
      controls['.__xe_comment_btn_more'].click(click)
    },
    async destroy (item, response) {
      deletion = response
      events['.__xe_comment_btn_destroy'].call(item, click)
    }
  }
}

for (const reverse of [true, false]) {
  test(`More retains prior pages and counts rows separately (reverse=${reverse})`, async () => {
    const parent = { id: 'p', head: '3', reply: '', indent: 0 }
    const reply = { id: 'r', head: '3', reply: 'aaa', indent: 1 }
    const [first, second] = reverse ? [parent, reply] : [reply, parent]
    const page = { totalCount: 2, rowCount: 3, hasMore: true }
    const view = thread(reverse, { ...page, items: [first] })
    await Promise.resolve()
    assert.equal(view.remaining(), 2)
    await view.more({ ...page, items: [second] })
    assert.equal(view.remaining(), 1)
    await view.more({ ...page, items: [{ id: 'old', head: '2', reply: '', indent: 0 }], hasMore: false })
    assert.equal(view.requests[2].offsetReply, second.reply)
    assert.deepEqual(view.list.map(row => row.id), reverse ? ['p', 'r', 'old'] : ['old', 'p', 'r'])
    await view.destroy(reply, { totalCount: 1, rowCount: 2 })
    assert.equal(view.count(), 1)
    assert.deepEqual(view.list.map(row => row.id), reverse ? ['p', 'old'] : ['old', 'p'])
  })
}

test('Pending notices and repeated submissions do not consume a page slot or double count', async () => {
  const parent = { id: 'p', head: '3', reply: '', indent: 0 }
  const view = thread(true, { items: [parent], totalCount: 2, rowCount: 2, hasMore: true })
  await Promise.resolve()
  view.submit({ id: 'pending', indent: 0 }, { counted: false, totalCount: 2, rowCount: 2 })
  assert.equal(view.count(), 2)
  assert.equal(view.remaining(), 1)
  const reply = { id: 'child', parent_id: 'p', head: '3', reply: 'bbb', indent: 1 }
  const counts = { counted: true, totalCount: 3, rowCount: 3 }
  view.submit(reply, counts)
  view.submit(reply, counts)
  assert.equal(view.count(), 3)
  assert.equal(view.remaining(), 1)
  await view.more({ items: [reply, { id: 'old', head: '2', indent: 0 }], ...counts, hasMore: false })
  assert.equal(view.requests[1].offsetReply, '')
  assert.deepEqual(view.list.map(row => row.id), ['pending', 'p', 'child', 'old'])
  await view.destroy(parent, { totalCount: 1, rowCount: 1 })
  assert.equal(view.count(), 1)
  assert.deepEqual(view.list.map(row => row.id), ['pending', 'old'])
})

test('Blind deletion replaces only the parent and synchronizes the matching board header', async () => {
  const parent = { id: 'p', head: '2', indent: 0 }
  const reply = { id: 'r', head: '2', indent: 1 }
  const view = thread(true, { items: [parent, reply], totalCount: 2, rowCount: 2 })
  await Promise.resolve()
  assert.deepEqual(view.headers.map(header => header.textContent), ['2', '9'])
  const placeholder = { ...parent, deleted: true }
  await view.destroy(parent, { items: [placeholder], totalCount: 1, rowCount: 2 })
  assert.deepEqual(view.list, [placeholder, reply])
  assert.deepEqual(view.headers.map(header => header.textContent), ['1', '9'])
  assert.equal(view.count(), 1)
  await view.destroy(reply, { totalCount: 0, rowCount: 1 })
  assert.deepEqual(view.list, [placeholder])
  assert.equal(view.count(), 0)
  assert.equal(view.remaining(), 0)
})

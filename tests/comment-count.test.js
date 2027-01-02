const assert = require('node:assert/strict')
const { readFileSync } = require('node:fs')
const test = require('node:test')
const vm = require('node:vm')

// Drive the shipped service through its public events, with a minimal DOM for the comment skin.
function thread (reverse, firstPage, create = {}, editor = null) {
  const target = 'post["1"]'
  const headers = [target, 'other'].map(id => ({
    getAttribute: key => key === 'data-xe-comment-count' ? id : null, textContent: '9'
  }))
  const requests = []
  const actions = []
  const loaded = []
  const answers = [create]
  const controls = {}
  const events = {}
  const list = []
  const container = {
    props: { config: { reverse, removeType: 'blind', editor } },
    target_id: target, urls: { index: 'index', form: 'form', destroy: 'destroy', voteOn: 'vote' },
    getAttribute: key => key === 'data-target_id' ? target : null
  }
  const pages = [firstPage]
  function respond (data) {
    if (data instanceof Error) return Promise.reject(data)
    return Promise.resolve({ data: { XE_ASSET_LOAD: {}, ...data } })
  }
  function $ (node, context) {
    if (node && node.element) return node
    if (typeof node === 'string') {
      if (node.startsWith('<button')) node = {}
      else if (node.startsWith('button,')) node = context.buttons
      else if (node.startsWith('textarea')) node = context
      else {
        const scope = context && context !== container ? context : controls
        scope[node] ||= {}
        node = scope[node]
      }
    }
    return {
      element: node,
      length: 1,
      data (key, value) { if (value !== undefined) node[key] = value; return node[key] },
      is: selector => selector === 'form' ? !!node.buttons : selector === '.__xe_comment_list_item',
      on (type, selector, handler) {
        if (type === 'submit') node.submit = handler
        else events[selector] = handler
      },
      off (type) { delete node[type] },
      one (type, handler) { node[type] = handler; return this },
      html (form) { node.form = form; form.box = node },
      append (button) { node.retry = button.element; button.element.box = node },
      attr (key, value) { if (value === undefined) return node[key]; node[key] = value; return this },
      css () { return this },
      serialize: () => node.content,
      filter: () => $(node.filter(button => !button.disabled)),
      prop (name, value) { node.forEach(button => { button[name] = value }) },
      trigger (type) { if (type === 'reset') node.content = '' },
      hasClass: name => name === '__xe_assent',
      toggleClass () {},
      blur () {},
      click (handler) { node.click = handler },
      closest: () => $(node),
      text (value) { node.text = value; return this },
      show () { node.visible = true },
      hide () { node.visible = false },
      find (selector) {
        if (selector === '.__xe_comment_list') return $(list)
        return list.filter(item => selector === `[data-id="${item.id}"]`)
      },
      prepend (item) { list.unshift(item) },
      after (item) { list.splice(list.indexOf(node) + 1, 0, item) },
      before (item) { list.splice(list.indexOf(node), 0, item) },
      remove () {
        if (node.box) delete node.box[node.buttons ? 'form' : 'retry']
        else list.splice(list.indexOf(node), 1)
      }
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
      app: () => editor.start(),
      get (url, data) {
        if (url === 'form') {
          actions.push(data.mode)
          return respond(answers.shift())
        }
        requests.push(data)
        return respond(pages.shift())
      },
      post (url, data) {
        actions.push({ url, data })
        return respond(answers.shift())
      }
    }
  }
  const document = { querySelectorAll: selector => selector === '[data-xe-comment-count]' ? headers : [] }
  vm.runInNewContext(readFileSync(require.resolve('../assets/js/service.js'), 'utf8'), { window, document })
  let service
  window.comment.listen('loaded', function (items) {
    service = this
    loaded.push(Array.from(items, item => item.getId()))
  })
  window.comment.init(container)
  const click = { preventDefault () {} }
  return {
    list, headers, requests, actions, loaded,
    create: () => controls['.__xe_comment_form'],
    canLoad: () => controls['.__xe_comment_btn_more'].visible,
    action (item, name, response) {
      if (response) answers.push(response)
      events['.__xe_comment_btn_' + name].call(item, click)
    },
    retry (response) {
      answers.push(response)
      controls['.__xe_comment_form'].retry.click()
    },
    send (form, response) {
      if (response) answers.push(response)
      form.box.submit.call(form, click)
    },
    submit (row, data) {
      service.addSubmission(service.makeItems([row])[0], data)
    },
    count: () => controls['.__xe_comment_cnt'].text,
    remaining: () => controls['.__xe_comment_btn_more'].visible ? controls['.__xe_comment_remain_cnt'].text : 0,
    async more (...nextPages) {
      pages.push(...nextPages)
      controls['.__xe_comment_btn_more'].click(click)
    },
    async destroy (item, response) {
      this.action(item, 'destroy', { success: true, ...response })
    }
  }
}

const settle = () => new Promise(resolve => setImmediate(resolve))
const draft = () => ({ action: 'save', content: 'draft', buttons: [{ disabled: true }, { disabled: false }] })
const offline = new Error('offline')

for (const reverse of [true, false]) {
  test(`Overlapping pages keep the editor and retry the last server cursor (reverse=${reverse})`, async () => {
    const first = { id: 'a', head: 4, reply: '', indent: 0 }
    const cursor = { id: 'b', head: 3, reply: '001', indent: 0 }
    const older = { id: '__proto__', head: 2, reply: '02', indent: 0 }
    const counts = { totalCount: 4, rowCount: 4, hasMore: true }
    const view = thread(reverse, { ...counts, items: [first, cursor] })
    await settle()
    const form = draft()
    view.action(first, 'edit', { html: form })
    await settle()
    form.content = 'new text'
    const page = view.more({ ...counts, items: [{ ...cursor }, older, { ...older }] })
    view.more()
    await page
    assert.equal(view.requests.length, 2)
    assert.equal(view.requests[1].offsetReply, '001')
    assert.deepEqual(view.loaded, [['a', 'b'], ['__proto__']])
    assert.deepEqual(view.list.map(row => row.id), reverse ? ['a', 'b', '__proto__'] : ['__proto__', 'b', 'a'])
    assert.equal(view.list.find(row => row.id === 'a'), first)
    assert.equal(first['.__xe_comment_edit_form'].form, form)
    assert.equal(form.content, 'new text')
    assert.equal(view.remaining(), 1)
    await view.destroy(older, { totalCount: 3, rowCount: 3 })
    await view.more(offline)
    assert.equal(view.requests[2].offsetReply, '02')
    assert.equal(view.count(), 3)
    assert.equal(view.remaining(), 1)
    await view.more({ items: [{ id: 'd', head: 1 }], totalCount: 3, rowCount: 3, hasMore: false })
    assert.deepEqual(view.requests[3], view.requests[2])
    assert.equal(view.canLoad(), false)

    view.send(form, offline)
    view.send(form)
    await settle()
    assert.equal(form.content, 'new text')
    assert.deepEqual(form.buttons.map(button => button.disabled), [true, false])
    const edited = { id: 'a', head: 4, indent: 0 }
    view.send(form, { items: [edited], totalCount: 3, rowCount: 3 })
    await settle()
    assert.equal(view.list.find(row => row.id === 'a'), edited)
    view.action(edited, 'vote', { result: true, assent: 3, dissent: 0 })
    await settle()
    assert.equal(edited['.__xe_comment_count.__xe_assent'].text, 3)
    assert.equal(view.actions.filter(action => action.url === 'save').length, 2)
  })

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

test('Initial retries preserve the draft and disabled controls, and a late page cannot undo the save', async () => {
  const view = thread(false, offline, offline)
  await settle()
  assert.equal(view.canLoad(), true)
  const form = draft()
  view.retry({ html: form })
  await settle()
  assert.equal(view.create().form, form)
  form.content = 'my draft'
  view.send(form, offline)
  view.send(form)
  assert.equal(form.buttons[1].disabled, true)
  await settle()
  assert.equal(form.content, 'my draft')
  assert.deepEqual(form.buttons.map(button => button.disabled), [true, false])
  const saved = { id: 'saved', head: 2, indent: 0 }
  const page = { items: [saved], totalCount: 1, rowCount: 1, counted: true }
  view.send(form, page)
  view.more({ items: [], totalCount: 0, rowCount: 0 }, { ...page, hasMore: false })
  await settle()
  assert.deepEqual(view.actions, ['create', 'create', { url: 'save', data: 'my draft' }, { url: 'save', data: 'my draft' }])
  assert.equal(form.content, '')
  assert.deepEqual(form.buttons.map(button => button.disabled), [true, false])
  assert.deepEqual(view.requests[2], view.requests[1])
  assert.deepEqual(view.list, [saved])
  assert.equal(view.count(), 1)
  assert.equal(view.canLoad(), false)
})

test('Editor startup can be retried without submitting or replacing the form', async () => {
  let starts = 0
  const editor = {
    name: 'XEtextarea',
    async start () {
      if (++starts === 1) throw offline
      return { getEditor: async () => ({ create () {} }) }
    }
  }
  const form = draft()
  const view = thread(false, { items: [], totalCount: 0, rowCount: 0 }, { html: form }, editor)
  await settle()
  view.send(form)
  assert.deepEqual(view.actions, ['create'])
  form.retry.click()
  await settle()
  assert.equal(view.create().form, form)
  view.send(form, { items: [{ id: 'saved' }], totalCount: 1, rowCount: 1, counted: true })
  await settle()
  assert.deepEqual(view.actions[1], { url: 'save', data: 'draft' })
  assert.equal(view.count(), 1)
})

test('Rejected actions unlock, and a failed reply to the final reverse parent can be retried once', async () => {
  const last = { id: 'b', head: 1, indent: 0 }
  const items = [{ id: 'a', head: 2, indent: 0 }, last]
  const view = thread(true, { items, totalCount: 2, rowCount: 2, hasMore: false })
  await settle()
  for (const action of ['vote', 'destroy', 'edit', 'reply']) {
    const before = view.actions.length
    view.action(last, action, offline)
    view.action(last, action)
    await settle()
    assert.equal(view.actions.length, before + 1)
    assert.equal(view.count(), 2)
  }
  const form = draft()
  view.action(last, 'reply', { html: form })
  await settle()
  view.send(form, offline)
  view.action(last, 'reply')
  await settle()
  assert.equal(last['.__xe_comment_reply_form'].form, form)
  assert.equal(form.content, 'draft')
  assert.deepEqual(form.buttons.map(button => button.disabled), [true, false])
  const child = { id: 'c', head: 1, parent_id: 'b', indent: 1 }
  view.send(form, { items: [child], counted: true, totalCount: 3, rowCount: 3 })
  view.send(form)
  await settle()
  assert.deepEqual(view.list.map(row => row.id), ['a', 'b', 'c'])
  assert.equal(view.count(), 3)
  assert.equal(view.actions.filter(action => action.url === 'save').length, 2)
  await view.destroy(last, { totalCount: 1, rowCount: 1 })
  assert.deepEqual(view.list.map(row => row.id), ['a'])
})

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

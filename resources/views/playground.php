<?php
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$openaiPrefix = $navPaths['openai'] ?? '/v1';
$mirrorApiPrefix = $navPaths['mirror_api'] ?? '/claude-mirror/api';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Claude Mirror API Playground</title>
  <style>
    :root { --bg: #f8fafc; --card: #ffffff; --border: #e2e8f0; --text: #0f172a; --muted: #64748b; --accent: #c2410c; }
    * { box-sizing: border-box; }
    body { font-family: ui-sans-serif, system-ui, -apple-system, sans-serif; background: var(--bg); color: var(--text); margin: 0; line-height: 1.45; }
    .pg-shell { max-width: 1400px; margin: 0 auto; padding: 18px 20px 32px; display: grid; grid-template-columns: 248px minmax(0, 1fr) 310px; gap: 16px; align-items: start; }
    .card { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 15px; min-width: 0; }
    .rail-title { font-size: 11px; text-transform: uppercase; letter-spacing: .05em; color: var(--muted); font-weight: 700; margin: 12px 0 8px; }
    .rail-title:first-child { margin-top: 0; }
    .mode-btn { width: 100%; text-align: left; padding: 9px 11px; border-radius: 8px; border: 1px solid transparent; background: transparent; color: var(--text); font-size: 13px; font-weight: 600; cursor: pointer; margin-bottom: 6px; display: flex; flex-direction: column; align-items: flex-start; gap: 3px; }
    .mode-btn code { font-size: 11px; color: var(--muted); font-weight: 500; }
    .mode-btn:hover { background: #f1f5f9; }
    .mode-btn.is-active { background: #ffedd5; color: #9a3412; border-color: #fed7aa; }
    .mode-btn.is-active code { color: #9a3412; }
    .rail-link { display: block; padding: 7px 10px; font-size: 13px; color: #334155; text-decoration: none; border-radius: 8px; font-weight: 500; }
    .rail-link:hover { background: #f1f5f9; color: var(--text); }
    .top-bar { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 12px; }
    h1 { font-size: 18px; margin: 0; }
    .sub { font-size: 12px; color: var(--muted); }
    .btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; padding: 8px 12px; border-radius: 8px; border: 1px solid var(--border); background: var(--card); color: var(--text); text-decoration: none; font-size: 12px; font-weight: 600; cursor: pointer; }
    .btn:hover { background: #f1f5f9; }
    .btn-primary { background: #0f172a; color: #fff; border-color: #0f172a; }
    .btn-primary:hover { background: #1e293b; }
    .btn-danger { color: #b91c1c; border-color: #fecaca; background: #fef2f2; }
    label { display: block; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .03em; color: #334155; margin: 10px 0 4px; }
    input, textarea, select { width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 13px; font-family: inherit; background: #fff; color: var(--text); }
    select { appearance: none; padding-right: 28px; background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' viewBox='0 0 24 24' fill='none' stroke='%23475569' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E"); background-repeat: no-repeat; background-position: right 8px center; }
    textarea { font-family: ui-monospace, SFMono-Regular, monospace; font-size: 12px; min-height: 76px; resize: vertical; }
    .grid-url { display: grid; grid-template-columns: 1.1fr 1fr 1fr; gap: 10px; }
    .split-io { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-top: 14px; }
    .msg-card { border: 1px solid var(--border); border-radius: 10px; padding: 10px; margin-bottom: 10px; background: #fcfcfd; }
    .msg-head { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 6px; }
    .tab-row { display: flex; gap: 6px; border-bottom: 1px solid var(--border); padding-bottom: 8px; margin-bottom: 10px; }
    .tab-btn { padding: 6px 10px; border-radius: 7px; border: 1px solid transparent; background: transparent; font-size: 12px; font-weight: 600; color: var(--muted); cursor: pointer; }
    .tab-btn.is-active { background: #0f172a; color: #fff; }
    .out-box { background: #f8fafc; border: 1px solid var(--border); border-radius: 10px; padding: 12px; min-height: 280px; max-height: 560px; overflow: auto; white-space: pre-wrap; word-break: break-word; font-size: 13px; }
    .out-mono { font-family: ui-monospace, SFMono-Regular, monospace; font-size: 12px; }
    .think-box { background: #fff7ed; border: 1px solid #fed7aa; color: #9a3412; border-radius: 8px; padding: 8px 10px; font-size: 12px; margin-bottom: 10px; }
    .status-pill { display: inline-block; padding: 3px 9px; border-radius: 999px; font-size: 11px; font-weight: 600; background: #f1f5f9; color: #334155; }
    .status-pill.is-live { background: #dcfce7; color: #166534; }
    .status-pill.is-err { background: #fee2e2; color: #991b1b; }
    .check-row { display: flex; align-items: center; gap: 8px; margin-top: 9px; font-size: 12px; text-transform: none; letter-spacing: 0; font-weight: 500; }
    .check-row input { width: auto; }
    .hist-item { border: 1px solid var(--border); border-radius: 8px; padding: 8px 9px; margin-top: 7px; background: #fcfcfd; display: flex; justify-content: space-between; align-items: center; gap: 6px; font-size: 12px; }
    .hist-title { font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; cursor: pointer; flex: 1; }
    .attach-chip { display: inline-flex; align-items: center; gap: 6px; padding: 3px 8px; border-radius: 999px; background: #eff6ff; border: 1px solid #bfdbfe; color: #1e40af; font-size: 11px; margin: 4px 4px 0 0; }
    .sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0,0,0,0); border: 0; }
    @media (max-width: 1100px) { .pg-shell { grid-template-columns: 1fr; } .split-io, .grid-url { grid-template-columns: 1fr; } }
  </style>
</head>
<body>
  <?php
    $activeMenu = 'playground';
    $navBadge = 'Interactive /v1 Tester';
    $extraRightHtml = '<span class="status-pill">' . $e($poolStats['active'] ?? 0) . ' / ' . $e($poolStats['total'] ?? 0) . ' Active Accounts</span>';
    require __DIR__ . '/partials/nav.php';
  ?>

  <div class="pg-shell">
    <aside class="card">
      <div class="rail-title">Protocol Mode</div>
      <button type="button" id="mode_anthropic" class="mode-btn is-active">
        <span>Anthropic Messages (Native)</span><code>/v1/messages</code>
      </button>
      <button type="button" id="mode_openai" class="mode-btn">
        <span>OpenAI-Compatible Format</span><code>/v1/chat/completions</code>
      </button>
      <div class="mini-note" style="margin-top:6px;padding:9px 10px;border-radius:8px;background:#f8fafc;border:1px solid #e2e8f0;font-size:11px;color:#475569;line-height:1.45;">
        <strong>Why OpenAI format?</strong> Both modes run exclusively on your Claude accounts and Claude models. <code>/v1/chat/completions</code> is an industry-standard JSON adapter for apps that only speak the OpenAI request/response schema.
      </div>

      <div class="rail-title">Claude Mirror</div>
      <a class="rail-link" href="<?= $e($navPaths['home'] ?? '/') ?>">↗ Open Claude Web</a>
      <a class="rail-link" href="<?= $e($navPaths['api_docs'] ?? '/claude-mirror/api-docs') ?>">☵ Swagger API Docs</a>
      <a class="rail-link" href="<?= $e($navPaths['health'] ?? '/claude-mirror/health') ?>" target="_blank" rel="noopener">♥ Server Health JSON</a>
      <a class="rail-link" href="<?= $e($navPaths['diagnostics'] ?? '/claude-mirror/diagnostics') ?>" target="_blank" rel="noopener">⚙ Runtime Diagnostics</a>
    </aside>

    <main class="card">
      <div class="top-bar">
        <div>
          <h1 id="pg_heading">Anthropic Messages API Playground</h1>
          <div class="sub">Test Claude natively via <code>/v1/messages</code> or via the universal OpenAI-compatible <code>/v1/chat/completions</code> JSON adapter using your connected Claude session pool.</div>
        </div>
        <div style="display:flex;gap:8px;align-items:center;">
          <span id="pg_status" class="status-pill">Ready</span>
          <button type="button" id="btn_stop" class="btn btn-danger" style="display:none;">Stop</button>
          <button type="button" id="btn_run" class="btn btn-primary">Run (Ctrl+↵)</button>
        </div>
      </div>

      <form class="grid-url" onsubmit="return false;">
        <div>
          <label for="pg_base_url">Server Origin</label>
          <input id="pg_base_url" type="text" autocomplete="off" value="<?= $e(rtrim($baseUrl, '/')) ?>">
        </div>
        <div>
          <label for="pg_path">Endpoint Path</label>
          <input id="pg_path" type="text" autocomplete="off" value="<?= $e($openaiPrefix . '/messages') ?>">
        </div>
        <div>
          <label for="pg_api_key">Optional API Key (Bearer / x-api-key)</label>
          <input id="pg_api_key" type="password" autocomplete="new-password" placeholder="Uses session cookie if blank">
        </div>
      </form>

      <div class="split-io">
        <div>
          <label for="pg_system">System Instructions</label>
          <textarea id="pg_system" autocomplete="off" style="min-height:54px;" placeholder="Optional system prompt (e.g. Answer clearly and concisely.)"></textarea>

          <div style="display:flex;justify-content:space-between;align-items:center;margin-top:10px;">
            <span style="font-size:11px;font-weight:700;text-transform:uppercase;color:#334155;">Messages</span>
            <button type="button" id="btn_add_msg" class="btn">＋ Add Message</button>
          </div>

          <div id="pg_messages" style="margin-top:8px;"></div>

          <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:8px;">
            <label for="pg_file_input" class="btn" style="margin:0;text-transform:none;">📎 Attach File / Image</label>
            <input id="pg_file_input" type="file" style="position:absolute;width:1px;height:1px;opacity:0;overflow:hidden;">
            <span class="sub">Uploads text attachments or images to the last user turn.</span>
          </div>
          <div id="pg_attach_list"></div>
        </div>

        <div>
          <div class="tab-row">
            <button type="button" id="tab_output" class="tab-btn is-active">Output</button>
            <button type="button" id="tab_raw" class="tab-btn">Raw Response / SSE</button>
          </div>
          <div id="pane_output" class="out-box">
            <div id="thinking_preview" class="think-box" style="display:none;"></div>
            <div id="output_text" style="color:#475569;">Run a prompt to inspect the Claude response here.</div>
          </div>
          <pre id="pane_raw" class="out-box out-mono" style="display:none;margin:0;"></pre>
        </div>
      </div>
    </main>

    <aside class="card">
      <div class="rail-title">Configuration</div>

      <label for="pg_model">Model</label>
      <?php
        $defaultModelId = 'claude-sonnet-5-5';
        $hasDefault = false;
        foreach ($models as $mOpt) {
            if (($mOpt['id'] ?? '') === $defaultModelId && empty($mOpt['disabled'])) {
                $hasDefault = true;
                break;
            }
        }
        if (!$hasDefault) {
            foreach ($models as $mOpt) {
                if (empty($mOpt['disabled'])) {
                    $defaultModelId = (string) ($mOpt['id'] ?? $defaultModelId);
                    break;
                }
            }
        }
      ?>
      <select id="pg_model">
        <?php foreach ($models as $m): ?>
          <?php $isLocked = !empty($m['disabled']); ?>
          <option value="<?= $e($m['id']) ?>" <?= ($m['id'] ?? '') === $defaultModelId ? 'selected' : '' ?>>
            <?= $e(($m['name'] ?? $m['id']) . ' (' . ($m['minimum_tier'] ?? 'free') . ($isLocked ? ' · locked' : '') . ')') ?>
          </option>
        <?php endforeach; ?>
      </select>

      <label for="pg_custom_model">Manual Model Override (Optional)</label>
      <input id="pg_custom_model" type="text" autocomplete="off" placeholder="Leave empty to use dropdown">

      <label class="check-row" for="pg_stream"><input id="pg_stream" type="checkbox" checked> Stream SSE chunks live</label>
      <label class="check-row" for="pg_thinking"><input id="pg_thinking" type="checkbox"> Request extended thinking</label>
      <label class="check-row" for="pg_oneshot"><input id="pg_oneshot" type="checkbox"> One-shot (don't save conversation)</label>

      <label for="pg_conv_id">Conversation ID</label>
      <div style="display:flex;gap:6px;">
        <input id="pg_conv_id" type="text" autocomplete="off" placeholder="Auto-filled on first run">
        <button type="button" id="btn_new_conv" class="btn">New</button>
      </div>

      <div class="rail-title" style="margin-top:16px;">Tracked Conversations</div>
      <label for="pg_hist_search" class="sr-only">Search Conversations</label>
      <div style="display:flex;gap:6px;">
        <input id="pg_hist_search" type="text" autocomplete="off" placeholder="Search history...">
        <button type="button" id="btn_hist_refresh" class="btn">Refresh</button>
      </div>
      <div id="pg_history_list" style="margin-top:8px;">
        <div class="sub">No conversations loaded yet.</div>
      </div>
    </aside>
  </div>

  <script>
  (function () {
    var openaiPrefix = <?= json_encode($openaiPrefix, JSON_UNESCAPED_SLASHES) ?>;
    var mirrorApiPrefix = <?= json_encode($mirrorApiPrefix, JSON_UNESCAPED_SLASHES) ?>;
    var protocol = 'anthropic';
    var messages = [{ role: 'user', content: 'Say hello from Laravel Claude Mirror in one crisp sentence.' }];
    var attachedItems = [];
    var abortController = null;

    var modeAntBtn = document.getElementById('mode_anthropic');
    var modeOaiBtn = document.getElementById('mode_openai');
    var headingEl = document.getElementById('pg_heading');
    var pathEl = document.getElementById('pg_path');
    var baseEl = document.getElementById('pg_base_url');
    var keyEl = document.getElementById('pg_api_key');
    var systemEl = document.getElementById('pg_system');
    var msgContainer = document.getElementById('pg_messages');
    var statusEl = document.getElementById('pg_status');
    var runBtn = document.getElementById('btn_run');
    var stopBtn = document.getElementById('btn_stop');
    var outTextEl = document.getElementById('output_text');
    var thinkEl = document.getElementById('thinking_preview');
    var rawEl = document.getElementById('pane_raw');
    var paneOut = document.getElementById('pane_output');
    var tabOut = document.getElementById('tab_output');
    var tabRaw = document.getElementById('tab_raw');
    var convIdEl = document.getElementById('pg_conv_id');
    var attachListEl = document.getElementById('pg_attach_list');

    function setProtocol(next) {
      protocol = next;
      modeAntBtn.classList.toggle('is-active', next === 'anthropic');
      modeOaiBtn.classList.toggle('is-active', next === 'openai');
      headingEl.textContent = next === 'anthropic' ? 'Anthropic Messages API Playground' : 'OpenAI Chat Completions Playground';
      pathEl.value = openaiPrefix + (next === 'anthropic' ? '/messages' : '/chat/completions');
    }

    modeAntBtn.addEventListener('click', function () { setProtocol('anthropic'); });
    modeOaiBtn.addEventListener('click', function () { setProtocol('openai'); });

    tabOut.addEventListener('click', function () {
      tabOut.classList.add('is-active');
      tabRaw.classList.remove('is-active');
      paneOut.style.display = 'block';
      rawEl.style.display = 'none';
    });
    tabRaw.addEventListener('click', function () {
      tabRaw.classList.add('is-active');
      tabOut.classList.remove('is-active');
      paneOut.style.display = 'none';
      rawEl.style.display = 'block';
    });

    function renderMessages() {
      msgContainer.innerHTML = '';
      messages.forEach(function (m, idx) {
        var card = document.createElement('div');
        card.className = 'msg-card';

        var head = document.createElement('div');
        head.className = 'msg-head';

        var selId = 'pg_msg_role_' + idx;
        var lblRole = document.createElement('label');
        lblRole.className = 'sr-only';
        lblRole.htmlFor = selId;
        lblRole.textContent = 'Message ' + (idx + 1) + ' role';

        var sel = document.createElement('select');
        sel.id = selId;
        sel.style.width = 'auto';
        ['user', 'assistant'].forEach(function (r) {
          var opt = document.createElement('option');
          opt.value = r;
          opt.textContent = r;
          if (m.role === r) opt.selected = true;
          sel.appendChild(opt);
        });
        sel.addEventListener('change', function () { messages[idx].role = sel.value; });

        var rmBtn = document.createElement('button');
        rmBtn.type = 'button';
        rmBtn.className = 'btn';
        rmBtn.textContent = 'Remove';
        rmBtn.disabled = messages.length <= 1;
        rmBtn.addEventListener('click', function () {
          if (messages.length > 1) {
            messages.splice(idx, 1);
            renderMessages();
          }
        });

        head.appendChild(lblRole);
        head.appendChild(sel);
        head.appendChild(rmBtn);

        var taId = 'pg_msg_text_' + idx;
        var lblTa = document.createElement('label');
        lblTa.className = 'sr-only';
        lblTa.htmlFor = taId;
        lblTa.textContent = 'Message ' + (idx + 1) + ' content';

        var ta = document.createElement('textarea');
        ta.id = taId;
        ta.value = m.content;
        ta.addEventListener('input', function () { messages[idx].content = ta.value; });
        ta.addEventListener('keydown', function (ev) {
          if ((ev.ctrlKey || ev.metaKey) && ev.key === 'Enter') {
            ev.preventDefault();
            runRequest();
          }
        });

        card.appendChild(head);
        card.appendChild(lblTa);
        card.appendChild(ta);
        msgContainer.appendChild(card);
      });
    }

    function renderAttachments() {
      attachListEl.innerHTML = '';
      attachedItems.forEach(function (item, idx) {
        var chip = document.createElement('span');
        chip.className = 'attach-chip';
        chip.textContent = item.file_name + ' ';
        var x = document.createElement('button');
        x.type = 'button';
        x.textContent = '×';
        x.style.cssText = 'border:none;background:none;color:inherit;cursor:pointer;font-weight:700;';
        x.addEventListener('click', function () {
          attachedItems.splice(idx, 1);
          renderAttachments();
        });
        chip.appendChild(x);
        attachListEl.appendChild(chip);
      });
    }

    document.getElementById('btn_add_msg').addEventListener('click', function () {
      var lastRole = messages.length ? messages[messages.length - 1].role : 'assistant';
      messages.push({ role: lastRole === 'user' ? 'assistant' : 'user', content: '' });
      renderMessages();
    });

    document.getElementById('pg_file_input').addEventListener('change', async function (ev) {
      var file = ev.target.files && ev.target.files[0];
      if (!file) return;
      var fd = new FormData();
      fd.append('file', file);
      statusEl.textContent = 'Uploading...';
      try {
        var res = await fetch(mirrorApiPrefix + '/files', { method: 'POST', credentials: 'same-origin', body: fd });
        var data = await res.json();
        if (!res.ok) throw new Error(data.error || ('HTTP ' + res.status));
        attachedItems.push(data);
        renderAttachments();
        statusEl.textContent = 'Attached ' + file.name;
      } catch (err) {
        statusEl.textContent = 'Upload failed: ' + err.message;
      }
      ev.target.value = '';
    });

    function buildPayload() {
      var customModel = document.getElementById('pg_custom_model').value.trim();
      var model = customModel || document.getElementById('pg_model').value;
      var stream = document.getElementById('pg_stream').checked;
      var thinking = document.getElementById('pg_thinking').checked;
      var oneShot = document.getElementById('pg_oneshot').checked;
      var sys = systemEl.value.trim();

      var outMessages = messages.map(function (m, idx) {
        var isLastUser = idx === messages.length - 1 && m.role === 'user';
        if (!isLastUser || attachedItems.length === 0) {
          return { role: m.role, content: m.content };
        }
        var blocks = [{ type: 'text', text: m.content }];
        attachedItems.forEach(function (att) {
          if (att.kind === 'image') {
            blocks.push({ type: 'image', source: { type: 'base64', media_type: att.media_type, data: att.base64 } });
          } else if (att.kind === 'attachment' && att.attachment) {
            blocks.push({ type: 'text', text: "\n[File: " + att.attachment.file_name + "]\n" + att.attachment.extracted_content });
          }
        });
        return { role: m.role, content: blocks };
      });

      var body = { model: model, stream: stream, messages: outMessages };
      if (convIdEl.value.trim()) body.conversation_id = convIdEl.value.trim();
      if (oneShot) body.one_shot = true;
      if (thinking) body.thinking = { type: 'enabled' };
      if (protocol === 'anthropic') {
        body.max_tokens = 4096;
        if (sys) body.system = sys;
      } else if (sys) {
        body.messages.unshift({ role: 'system', content: sys });
      }
      return body;
    }

    async function runRequest() {
      if (abortController) abortController.abort();
      abortController = new AbortController();

      statusEl.className = 'status-pill is-live';
      statusEl.textContent = 'Running...';
      runBtn.disabled = true;
      stopBtn.style.display = 'inline-flex';
      outTextEl.style.color = '#0f172a';
      outTextEl.textContent = '';
      thinkEl.style.display = 'none';
      thinkEl.textContent = '';
      rawEl.textContent = '';

      var url = baseEl.value.replace(/\/+$/, '') + '/' + pathEl.value.replace(/^\/+/, '');
      var headers = { 'Content-Type': 'application/json', 'Accept': 'application/json, text/event-stream' };
      var key = keyEl.value.trim();
      if (key) {
        if (protocol === 'anthropic') headers['x-api-key'] = key;
        else headers['Authorization'] = 'Bearer ' + key;
      }

      try {
        var res = await fetch(url, {
          method: 'POST',
          headers: headers,
          credentials: 'same-origin',
          signal: abortController.signal,
          body: JSON.stringify(buildPayload())
        });

        var convHeader = res.headers.get('X-Mirror-Conversation-Id');
        if (convHeader) convIdEl.value = convHeader;

        var ctype = res.headers.get('Content-Type') || '';
        if (ctype.indexOf('text/event-stream') !== -1 && res.body) {
          var reader = res.body.getReader();
          var dec = new TextDecoder();
          var buf = '';
          while (true) {
            var step = await reader.read();
            if (step.done) break;
            var chunk = dec.decode(step.value, { stream: true });
            rawEl.textContent += chunk;
            buf += chunk.replace(/\r\n/g, '\n');
            var sep;
            while ((sep = buf.indexOf('\n\n')) !== -1) {
              var blk = buf.slice(0, sep);
              buf = buf.slice(sep + 2);
              blk.split('\n').forEach(function (line) {
                if (line.indexOf('data:') !== 0) return;
                var d = line.slice(5).trim();
                if (!d || d === '[DONE]') return;
                try {
                  var obj = JSON.parse(d);
                  if (obj.delta && obj.delta.text) outTextEl.textContent += obj.delta.text;
                  else if (obj.choices && obj.choices[0] && obj.choices[0].delta && obj.choices[0].delta.content) {
                    outTextEl.textContent += obj.choices[0].delta.content;
                  }
                } catch (_e) {}
              });
            }
          }
          statusEl.className = 'status-pill';
          statusEl.textContent = 'Completed (HTTP ' + res.status + ')';
        } else {
          var txt = await res.text();
          rawEl.textContent = txt;
          try {
            var json = JSON.parse(txt);
            if (!res.ok) throw new Error((json.error && json.error.message) || ('HTTP ' + res.status));
            if (Array.isArray(json.content)) {
              var th = json.content.filter(function (c) { return c.type === 'thinking'; }).map(function (c) { return c.thinking; }).join('\n');
              if (th) { thinkEl.textContent = 'Thinking:\n' + th; thinkEl.style.display = 'block'; }
              outTextEl.textContent = json.content.filter(function (c) { return c.type === 'text'; }).map(function (c) { return c.text; }).join('\n');
            } else if (json.choices && json.choices[0] && json.choices[0].message) {
              outTextEl.textContent = json.choices[0].message.content || '';
            }
            statusEl.className = 'status-pill';
            statusEl.textContent = 'Done (HTTP ' + res.status + ')';
          } catch (e2) {
            statusEl.className = 'status-pill is-err';
            statusEl.textContent = e2.message;
            outTextEl.textContent = txt;
          }
        }
        loadHistory();
      } catch (err) {
        statusEl.className = err.name === 'AbortError' ? 'status-pill' : 'status-pill is-err';
        statusEl.textContent = err.name === 'AbortError' ? 'Stopped' : ('Error: ' + err.message);
      } finally {
        runBtn.disabled = false;
        stopBtn.style.display = 'none';
        abortController = null;
      }
    }

    runBtn.addEventListener('click', runRequest);
    stopBtn.addEventListener('click', function () { if (abortController) abortController.abort(); });

    document.getElementById('btn_new_conv').addEventListener('click', function () {
      convIdEl.value = '';
      messages = [{ role: 'user', content: '' }];
      attachedItems = [];
      renderMessages();
      renderAttachments();
      outTextEl.textContent = 'Started a clean conversation.';
      rawEl.textContent = '';
    });

    async function loadHistory() {
      var listEl = document.getElementById('pg_history_list');
      var q = document.getElementById('pg_hist_search').value.trim();
      var url = q ? (mirrorApiPrefix + '/conversations/search?q=' + encodeURIComponent(q)) : (mirrorApiPrefix + '/conversations');
      try {
        var res = await fetch(url, { credentials: 'same-origin' });
        var data = await res.json();
        var rows = data.conversations || [];
        if (rows.length === 0) {
          listEl.innerHTML = '<div class="sub">No matching conversations.</div>';
          return;
        }
        listEl.innerHTML = '';
        rows.forEach(function (row) {
          var item = document.createElement('div');
          item.className = 'hist-item';
          var title = document.createElement('div');
          title.className = 'hist-title';
          title.title = row.title || row.conversation_id;
          title.textContent = row.title || row.conversation_id;
          title.addEventListener('click', async function () {
            var d = await (await fetch(mirrorApiPrefix + '/conversations/' + encodeURIComponent(row.conversation_id), { credentials: 'same-origin' })).json();
            convIdEl.value = d.conversation_id;
            messages = Array.isArray(d.messages) && d.messages.length ? d.messages : [{ role: 'user', content: '' }];
            renderMessages();
          });
          var del = document.createElement('button');
          del.type = 'button';
          del.className = 'btn btn-danger';
          del.style.padding = '3px 7px';
          del.textContent = '×';
          del.addEventListener('click', async function () {
            await fetch(mirrorApiPrefix + '/conversations/' + encodeURIComponent(row.conversation_id), { method: 'DELETE', credentials: 'same-origin' });
            if (convIdEl.value === row.conversation_id) convIdEl.value = '';
            loadHistory();
          });
          item.appendChild(title);
          item.appendChild(del);
          listEl.appendChild(item);
        });
      } catch (_e) {}
    }

    document.getElementById('btn_hist_refresh').addEventListener('click', loadHistory);
    document.getElementById('pg_hist_search').addEventListener('input', loadHistory);

    renderMessages();
    loadHistory();
  })();
  </script>
</body>
</html>

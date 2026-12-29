<?php
/**
 * WapPress Static Form Handler
 *
 * Enables WordPress forms (Contact Form 7, WPForms, Elementor, Fluent Forms,
 * Gravity Forms, and standard HTML forms) to send emails on static sites via
 * the deployed Cloudflare Worker (POST /_wappress/form) and Email HTTP APIs
 * (Resend, Brevo, Mailgun, or Custom Webhook).
 */

defined('ABSPATH') || exit;

class WapPress_Forms {

    /** @var callable|null */
    private $log_callback;

    /**
     * @param callable|null $log_callback Log callback function($type, $message).
     */
    public function __construct($log_callback = null) {
        $this->log_callback = $log_callback;
    }

    private function log($type, $message) {
        if (is_callable($this->log_callback)) {
            call_user_func($this->log_callback, $type, $message);
        }
    }

    /**
     * Check whether Static Form Handler is enabled.
     *
     * @return bool
     */
    public function is_enabled() {
        return (bool) get_option('wappress_forms_enabled', 0);
    }

    /**
     * Get configured provider key.
     *
     * @return string resend|brevo|mailgun|webhook
     */
    public function get_provider() {
        $provider = (string) get_option('wappress_forms_provider', 'resend');
        return in_array($provider, ['resend', 'brevo', 'mailgun', 'webhook'], true) ? $provider : 'resend';
    }

    /**
     * Process exported HTML: detect eligible <form> elements, inject honeypot,
     * optional Cloudflare Turnstile widget, and lightweight JS submit handler.
     *
     * @param string $html Exported HTML document.
     * @return string
     */
    public function process_html($html) {
        if (!$this->is_enabled() || !is_string($html) || stripos($html, '<form') === false) {
            return $html;
        }

        $dom = new DOMDocument();
        libxml_use_internal_errors(true);

        $encoded_html = function_exists('mb_encode_numericentity')
            ? mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, ~0], 'UTF-8')
            : $html;

        @$dom->loadHTML($encoded_html);
        libxml_clear_errors();

        $xpath = new DOMXPath($dom);
        $forms = $xpath->query('//form');

        if (!$forms || $forms->length === 0) {
            return $html;
        }

        $turnstile_site_key = trim((string) get_option('wappress_forms_turnstile_site_key', ''));
        $matched_count      = 0;

        foreach ($forms as $form) {
            if (!($form instanceof DOMElement)) {
                continue;
            }

            if (!$this->should_intercept_form($form, $xpath)) {
                continue;
            }

            $form->setAttribute('data-wappress-form', '1');
            $form->setAttribute('action', '/_wappress/form');
            $form->setAttribute('method', 'post');

            $file_inputs = $xpath->query('.//input[@type="file"]', $form);
            if ($file_inputs && $file_inputs->length > 0) {
                $form->setAttribute('enctype', 'multipart/form-data');
            }

            // Inject hidden honeypot field for bot protection.
            $existing_hp = $xpath->query('.//input[@name="_wappress_hp"]', $form);
            if (!$existing_hp || $existing_hp->length === 0) {
                $hp = $dom->createElement('input');
                $hp->setAttribute('type', 'text');
                $hp->setAttribute('name', '_wappress_hp');
                $hp->setAttribute('value', '');
                $hp->setAttribute('tabindex', '-1');
                $hp->setAttribute('autocomplete', 'off');
                $hp->setAttribute('aria-hidden', 'true');
                $hp->setAttribute('style', 'position:absolute;left:-9999px;top:auto;width:1px;height:1px;overflow:hidden;opacity:0;pointer-events:none;');
                $form->appendChild($hp);
            }

            // Inject Cloudflare Turnstile widget if configured and not already present.
            if ($turnstile_site_key !== '') {
                $existing_ts = $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " cf-turnstile ")]', $form);
                if (!$existing_ts || $existing_ts->length === 0) {
                    $ts_div = $dom->createElement('div');
                    $ts_div->setAttribute('class', 'cf-turnstile');
                    $ts_div->setAttribute('data-sitekey', $turnstile_site_key);
                    $ts_div->setAttribute('style', 'margin:12px 0;');

                    $submit_nodes = $xpath->query('.//button[@type="submit"] | .//input[@type="submit"]', $form);
                    if ($submit_nodes && $submit_nodes->length > 0) {
                        $submit_el = $submit_nodes->item(0);
                        if ($submit_el && $submit_el->parentNode) {
                            $submit_el->parentNode->insertBefore($ts_div, $submit_el);
                        } else {
                            $form->appendChild($ts_div);
                        }
                    } else {
                        $form->appendChild($ts_div);
                    }
                }
            }

            $matched_count++;
        }

        if ($matched_count === 0) {
            return $html;
        }

        $processed = (string) $dom->saveHTML();

        // Inject Turnstile API script once if configured.
        if ($turnstile_site_key !== '' && strpos($processed, 'challenges.cloudflare.com/turnstile') === false) {
            $ts_script = '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>';
            $processed = preg_replace('/<\/head>/i', $ts_script . "\n</head>", $processed, 1);
        }

        // Inject lightweight form interceptor script once before </body>.
        if (strpos($processed, 'id="wappress-form-handler"') === false) {
            $handler_script = $this->get_frontend_script();
            $processed      = preg_replace('/<\/body>/i', $handler_script . "\n</body>", $processed, 1);
        }

        return $processed;
    }

    /**
     * Determine if a <form> element should be intercepted by WapPress Static Forms.
     *
     * @param DOMElement $form  Form element.
     * @param DOMXPath   $xpath XPath instance.
     * @return bool
     */
    private function should_intercept_form(DOMElement $form, DOMXPath $xpath) {
        if ($form->hasAttribute('data-wappress-no-intercept')) {
            return false;
        }

        $role   = strtolower(trim($form->getAttribute('role')));
        $class  = strtolower(' ' . $form->getAttribute('class') . ' ');
        $id     = strtolower(trim($form->getAttribute('id')));
        $action = strtolower(trim($form->getAttribute('action')));
        $method = strtolower(trim($form->getAttribute('method')));

        // Exclude search, login, register, comment, and WooCommerce cart/checkout forms.
        if ($role === 'search') {
            return false;
        }

        $excluded_classes = ['search-form', 'searchform', 'wp-block-search', 'woocommerce-product-search', 'loginform', 'comment-form'];
        foreach ($excluded_classes as $ex_cls) {
            if (strpos($class, ' ' . $ex_cls . ' ') !== false || strpos($class, $ex_cls) !== false) {
                return false;
            }
        }

        if (in_array($id, ['searchform', 'loginform', 'registerform', 'commentform'], true)) {
            return false;
        }

        if (strpos($action, 'wp-login.php') !== false || strpos($action, 'wp-comments-post.php') !== false) {
            return false;
        }

        // Exclude forms that contain WordPress search input name="s".
        $search_inputs = $xpath->query('.//input[@name="s"]', $form);
        if ($search_inputs && $search_inputs->length > 0) {
            return false;
        }

        // Known WordPress form plugins are always intercepted.
        $known_plugin_classes = ['wpcf7-form', 'wpforms-form', 'elementor-form', 'frm-fluent-form', 'gform_form', 'nf-form-cont', 'wsf-form'];
        foreach ($known_plugin_classes as $plugin_cls) {
            if (strpos($class, $plugin_cls) !== false) {
                return true;
            }
        }

        // Otherwise intercept standard POST forms (skip GET forms like filters/search).
        if ($method === 'get') {
            return false;
        }

        return $method === 'post' || $form->hasAttribute('data-wappress-form');
    }

    /**
     * Build inline vanilla JS handler injected into pages that contain forms.
     *
     * @return string
     */
    private function get_frontend_script() {
        $success_msg = (string) get_option('wappress_forms_success_message', 'Thank you! Your message has been sent.');
        $error_msg   = (string) get_option('wappress_forms_error_message', 'Sorry, something went wrong. Please try again.');

        $success_json = wp_json_encode($success_msg);
        $error_json   = wp_json_encode($error_msg);

        return '<script id="wappress-form-handler">'
            . '(function(){'
            . 'var DEFAULT_OK=' . $success_json . ';'
            . 'var DEFAULT_ERR=' . $error_json . ';'
            . 'function showMsg(form,ok,text){'
            . 'var box=form.querySelector(".wappress-form-status");'
            . 'if(!box){box=document.createElement("div");box.className="wappress-form-status";box.setAttribute("role","alert");box.style.cssText="margin-top:12px;padding:12px 16px;border-radius:8px;font-size:14px;line-height:1.5;";form.appendChild(box);}'
            . 'box.style.background=ok?"#ecfdf5":"#fef2f2";'
            . 'box.style.border=ok?"1px solid #a7f3d0":"#fecaca";'
            . 'box.style.color=ok?"#065f46":"#991b1b";'
            . 'box.textContent=text||(ok?DEFAULT_OK:DEFAULT_ERR);'
            . '}'
            . 'document.addEventListener("submit",function(e){'
            . 'var form=e.target;'
            . 'if(!form||!form.matches||!form.matches("form[data-wappress-form]")){return;}'
            . 'e.preventDefault();'
            . 'e.stopImmediatePropagation();'
            . 'if(typeof form.checkValidity==="function"&&!form.checkValidity()){if(typeof form.reportValidity==="function"){form.reportValidity();}return;}'
            . 'var btn=form.querySelector("button[type=submit],input[type=submit]");'
            . 'var origText=btn?(btn.tagName==="INPUT"?btn.value:btn.textContent):"";'
            . 'if(btn){btn.disabled=true;if(btn.tagName==="INPUT"){btn.value="Sending...";}else{btn.textContent="Sending...";}}'
            . 'var fd=new FormData(form);'
            . 'fd.append("_wappress_page_url",window.location.href);'
            . 'fd.append("_wappress_page_title",document.title||"");'
            . 'fetch("/_wappress/form",{method:"POST",headers:{"Accept":"application/json"},body:fd})'
            . '.then(function(r){return r.json().catch(function(){return {success:false,message:DEFAULT_ERR};}).then(function(d){return {ok:r.ok&&d&&d.success,data:d};});})'
            . '.then(function(res){'
            . 'if(res.ok){showMsg(form,true,(res.data&&res.data.message)||DEFAULT_OK);form.reset();if(window.turnstile&&typeof window.turnstile.reset==="function"){try{window.turnstile.reset();}catch(_){}}}'
            . 'else{showMsg(form,false,(res.data&&res.data.message)||DEFAULT_ERR);}'
            . '})'
            . '.catch(function(){showMsg(form,false,DEFAULT_ERR);})'
            . '.finally(function(){if(btn){btn.disabled=false;if(btn.tagName==="INPUT"){btn.value=origText;}else{btn.textContent=origText;}}});'
            . '},true);'
            . '})();'
            . '</script>';
    }

    /**
     * Build Cloudflare Worker bindings array (plain_text + secret_text + assets).
     *
     * @return array
     */
    public function get_worker_bindings() {
        $bindings = [
            ['type' => 'assets', 'name' => 'ASSETS'],
            ['type' => 'plain_text', 'name' => 'WAPPRESS_FORM_ENABLED', 'text' => $this->is_enabled() ? '1' : '0'],
            ['type' => 'plain_text', 'name' => 'WAPPRESS_FORM_PROVIDER', 'text' => $this->get_provider()],
            ['type' => 'plain_text', 'name' => 'WAPPRESS_FORM_TO', 'text' => (string) get_option('wappress_forms_to_email', get_option('admin_email', ''))],
            ['type' => 'plain_text', 'name' => 'WAPPRESS_FORM_FROM', 'text' => (string) get_option('wappress_forms_from_email', '')],
            ['type' => 'plain_text', 'name' => 'WAPPRESS_FORM_FROM_NAME', 'text' => (string) get_option('wappress_forms_from_name', get_bloginfo('name'))],
            ['type' => 'plain_text', 'name' => 'WAPPRESS_FORM_SUBJECT', 'text' => (string) get_option('wappress_forms_subject', 'New Form Submission')],
            ['type' => 'plain_text', 'name' => 'WAPPRESS_FORM_SUCCESS_MSG', 'text' => (string) get_option('wappress_forms_success_message', 'Thank you! Your message has been sent.')],
            ['type' => 'plain_text', 'name' => 'WAPPRESS_FORM_WEBHOOK_URL', 'text' => (string) get_option('wappress_forms_webhook_url', '')],
            ['type' => 'plain_text', 'name' => 'WAPPRESS_MAILGUN_DOMAIN', 'text' => (string) get_option('wappress_forms_mailgun_domain', '')],
            ['type' => 'plain_text', 'name' => 'WAPPRESS_MAILGUN_REGION', 'text' => (string) get_option('wappress_forms_mailgun_region', 'us')],
        ];

        $api_key = (string) get_option('wappress_forms_api_key', '');
        if ($api_key !== '') {
            $bindings[] = [
                'type' => 'secret_text',
                'name' => 'WAPPRESS_FORM_API_KEY',
                'text' => $api_key,
            ];
        }

        $turnstile_secret = (string) get_option('wappress_forms_turnstile_secret', '');
        if ($turnstile_secret !== '') {
            $bindings[] = [
                'type' => 'secret_text',
                'name' => 'WAPPRESS_TURNSTILE_SECRET',
                'text' => $turnstile_secret,
            ];
        }

        return $bindings;
    }

    /**
     * Generate the Cloudflare Worker ES module script (main.js).
     * Handles POST /_wappress/form and serves static assets via env.ASSETS.
     *
     * @return string
     */
    public function get_worker_script() {
        return <<<'JS'
const INTERNAL_FIELD_PREFIXES = ['_wpcf7', '_wpnonce', '_wp_http_referer', '_wappress_', 'cf-turnstile-response', 'elementor_form_nonce', 'wpforms[nonce]'];
const MAX_ATTACHMENTS = 5;
const MAX_FILE_SIZE = 5 * 1024 * 1024; // 5 MB per file
const MAX_TOTAL_FILE_SIZE = 10 * 1024 * 1024; // 10 MB total
const BLOCKED_EXTENSIONS = new Set([
  'exe', 'bat', 'cmd', 'com', 'msi', 'scr', 'pif', 'vbs', 'vbe', 'js', 'jse', 'mjs', 'cjs',
  'wsf', 'wsh', 'ps1', 'sh', 'bash', 'zsh', 'php', 'phtml', 'phar', 'asp', 'aspx', 'jsp',
  'cgi', 'pl', 'py', 'rb', 'jar', 'dll', 'so', 'dylib', 'app', 'dmg', 'apk', 'iso', 'lnk', 'reg', 'hta'
]);

class ValidationError extends Error {
  constructor(message) {
    super(message);
    this.name = 'ValidationError';
  }
}

function formatBytes(bytes) {
  if (!Number.isFinite(bytes) || bytes < 1024) return `${Math.max(0, bytes || 0)} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
}

function sanitizeFilename(name) {
  const base = String(name || 'attachment')
    .replace(/^.*[/\\]/, '')
    .replace(/[\x00-\x1f\x7f<>:"|?*]/g, '_')
    .trim();
  return (base || 'attachment').slice(0, 150);
}

function arrayBufferToBase64(buffer) {
  const bytes = new Uint8Array(buffer);
  const chunkSize = 0x8000;
  let binary = '';
  for (let i = 0; i < bytes.length; i += chunkSize) {
    const chunk = bytes.subarray(i, i + chunkSize);
    binary += String.fromCharCode(...chunk);
  }
  return btoa(binary);
}

function jsonResponse(data, status = 200) {
  return new Response(JSON.stringify(data), {
    status,
    headers: {
      'Content-Type': 'application/json; charset=utf-8',
      'Cache-Control': 'no-store'
    }
  });
}

function escapeHtml(str) {
  return String(str)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

function isInternalField(key) {
  const k = String(key || '').toLowerCase();
  if (!k || k === 'action' || k === 'form_id' || k === 'post_id' || k === 'queried_id' || k === 'g-recaptcha-response') {
    return true;
  }
  return INTERNAL_FIELD_PREFIXES.some((prefix) => k === prefix || k.startsWith(prefix));
}

function formatFieldLabel(key) {
  return String(key)
    .replace(/^form_fields\[(.+)\]$/i, '$1')
    .replace(/^wpforms\[fields\]\[(.+)\]$/i, 'Field $1')
    .replace(/[_-]+/g, ' ')
    .replace(/\b\w/g, (c) => c.toUpperCase())
    .trim();
}

function detectReplyTo(fields) {
  const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
  for (const [key, value] of fields) {
    const k = key.toLowerCase();
    const v = String(value || '').trim();
    if ((k.includes('email') || k.includes('mail')) && emailRegex.test(v)) {
      return v;
    }
  }
  for (const [, value] of fields) {
    const v = String(value || '').trim();
    if (emailRegex.test(v)) {
      return v;
    }
  }
  return '';
}

function buildEmailBodies(fields, meta) {
  const rows = fields.map(([key, value]) => {
    const label = escapeHtml(formatFieldLabel(key));
    const val = escapeHtml(String(value)).replace(/\n/g, '<br>');
    return `<tr><td style="padding:8px 12px;border:1px solid #e2e8f0;background:#f8fafc;font-weight:600;width:30%;vertical-align:top;">${label}</td><td style="padding:8px 12px;border:1px solid #e2e8f0;vertical-align:top;">${val}</td></tr>`;
  }).join('');

  const html = `<!DOCTYPE html><html><body style="font-family:system-ui,-apple-system,sans-serif;color:#0f172a;line-height:1.5;">
    <h2 style="margin:0 0 12px;">${escapeHtml(meta.subject)}</h2>
    <table style="border-collapse:collapse;width:100%;max-width:640px;font-size:14px;">${rows}</table>
    <p style="margin-top:16px;font-size:12px;color:#64748b;">Submitted from: ${escapeHtml(meta.pageUrl || 'Static Site')}<br>Time (UTC): ${escapeHtml(meta.submittedAt)}</p>
  </body></html>`;

  const textLines = fields.map(([key, value]) => `${formatFieldLabel(key)}: ${value}`);
  textLines.push('', `Submitted from: ${meta.pageUrl || 'Static Site'}`, `Time (UTC): ${meta.submittedAt}`);

  return { html, text: textLines.join('\n') };
}

async function parseSubmission(request) {
  const contentType = (request.headers.get('content-type') || '').toLowerCase();
  const entries = [];
  const attachments = [];

  if (contentType.includes('application/json')) {
    const data = await request.json();
    if (data && typeof data === 'object') {
      for (const [k, v] of Object.entries(data)) {
        if (Array.isArray(v)) {
          entries.push([k, v.map((item) => String(item ?? '')).join(', ')]);
        } else {
          entries.push([k, String(v ?? '')]);
        }
      }
    }
    return { entries, attachments };
  }

  const formData = await request.formData();
  const grouped = new Map();
  let totalFileSize = 0;

  for (const [k, v] of formData.entries()) {
    let val = '';

    if (typeof v === 'string') {
      val = v;
    } else if (v && typeof v.arrayBuffer === 'function') {
      const size = Number(v.size || 0);
      const rawName = String(v.name || '').trim();
      if (size === 0 && rawName === '') {
        continue;
      }

      const filename = sanitizeFilename(rawName || 'attachment');
      const extMatch = filename.match(/\.([a-z0-9]+)$/i);
      const ext = extMatch ? extMatch[1].toLowerCase() : '';

      if (ext && BLOCKED_EXTENSIONS.has(ext)) {
        throw new ValidationError(`File type .${ext} is not allowed for security reasons.`);
      }
      if (attachments.length >= MAX_ATTACHMENTS) {
        throw new ValidationError(`Too many files attached (maximum ${MAX_ATTACHMENTS} files).`);
      }
      if (size > MAX_FILE_SIZE) {
        throw new ValidationError(`File "${filename}" exceeds the ${formatBytes(MAX_FILE_SIZE)} size limit.`);
      }
      if (totalFileSize + size > MAX_TOTAL_FILE_SIZE) {
        throw new ValidationError(`Total attachment size exceeds the ${formatBytes(MAX_TOTAL_FILE_SIZE)} limit.`);
      }

      const bytes = await v.arrayBuffer();
      totalFileSize += bytes.byteLength;

      attachments.push({
        field: k,
        filename,
        contentType: v.type || 'application/octet-stream',
        size: bytes.byteLength,
        bytes,
        base64: arrayBufferToBase64(bytes)
      });

      val = `${filename} (${formatBytes(bytes.byteLength)})`;
    }

    if (grouped.has(k)) {
      grouped.set(k, grouped.get(k) + ', ' + val);
    } else {
      grouped.set(k, val);
    }
  }

  for (const [k, v] of grouped.entries()) {
    entries.push([k, v]);
  }
  return { entries, attachments };
}

async function verifyTurnstile(secret, token, ip) {
  if (!secret) return true;
  if (!token) return false;

  const body = new URLSearchParams();
  body.set('secret', secret);
  body.set('response', token);
  if (ip) body.set('remoteip', ip);

  const resp = await fetch('https://challenges.cloudflare.com/turnstile/v0/siteverify', {
    method: 'POST',
    body
  });
  if (!resp.ok) return false;
  const result = await resp.json();
  return Boolean(result && result.success);
}

async function sendViaResend(env, payload) {
  const from = env.WAPPRESS_FORM_FROM_NAME
    ? `${env.WAPPRESS_FORM_FROM_NAME} <${env.WAPPRESS_FORM_FROM}>`
    : env.WAPPRESS_FORM_FROM;

  const body = {
    from,
    to: env.WAPPRESS_FORM_TO.split(',').map((s) => s.trim()).filter(Boolean),
    subject: payload.subject,
    html: payload.html,
    text: payload.text
  };
  if (payload.replyTo) body.reply_to = payload.replyTo;
  if (payload.attachments && payload.attachments.length > 0) {
    body.attachments = payload.attachments.map((att) => ({
      filename: att.filename,
      content: att.base64,
      content_type: att.contentType
    }));
  }

  const resp = await fetch('https://api.resend.com/emails', {
    method: 'POST',
    headers: {
      'Authorization': `Bearer ${env.WAPPRESS_FORM_API_KEY}`,
      'Content-Type': 'application/json'
    },
    body: JSON.stringify(body)
  });

  if (!resp.ok) {
    const errText = await resp.text();
    throw new Error(`Resend API error (${resp.status}): ${errText.slice(0, 200)}`);
  }
}

async function sendViaBrevo(env, payload) {
  const toList = env.WAPPRESS_FORM_TO.split(',').map((s) => s.trim()).filter(Boolean).map((email) => ({ email }));
  const body = {
    sender: {
      name: env.WAPPRESS_FORM_FROM_NAME || 'WapPress',
      email: env.WAPPRESS_FORM_FROM
    },
    to: toList,
    subject: payload.subject,
    htmlContent: payload.html,
    textContent: payload.text
  };
  if (payload.replyTo) body.replyTo = { email: payload.replyTo };
  if (payload.attachments && payload.attachments.length > 0) {
    body.attachment = payload.attachments.map((att) => ({
      name: att.filename,
      content: att.base64
    }));
  }

  const resp = await fetch('https://api.brevo.com/v3/smtp/email', {
    method: 'POST',
    headers: {
      'api-key': env.WAPPRESS_FORM_API_KEY,
      'Content-Type': 'application/json'
    },
    body: JSON.stringify(body)
  });

  if (!resp.ok) {
    const errText = await resp.text();
    throw new Error(`Brevo API error (${resp.status}): ${errText.slice(0, 200)}`);
  }
}

async function sendViaMailgun(env, payload) {
  const domain = (env.WAPPRESS_MAILGUN_DOMAIN || '').trim();
  if (!domain) throw new Error('Mailgun domain is not configured');

  const apiHost = env.WAPPRESS_MAILGUN_REGION === 'eu' ? 'api.eu.mailgun.net' : 'api.mailgun.net';
  const from = env.WAPPRESS_FORM_FROM_NAME
    ? `${env.WAPPRESS_FORM_FROM_NAME} <${env.WAPPRESS_FORM_FROM}>`
    : env.WAPPRESS_FORM_FROM;

  const auth = btoa(`api:${env.WAPPRESS_FORM_API_KEY}`);
  const hasAttachments = payload.attachments && payload.attachments.length > 0;
  let resp;

  if (hasAttachments) {
    const form = new FormData();
    form.append('from', from);
    form.append('to', env.WAPPRESS_FORM_TO);
    form.append('subject', payload.subject);
    form.append('text', payload.text);
    form.append('html', payload.html);
    if (payload.replyTo) form.append('h:Reply-To', payload.replyTo);
    for (const att of payload.attachments) {
      form.append('attachment', new Blob([att.bytes], { type: att.contentType }), att.filename);
    }

    resp = await fetch(`https://${apiHost}/v3/${domain}/messages`, {
      method: 'POST',
      headers: {
        'Authorization': `Basic ${auth}`
      },
      body: form
    });
  } else {
    const form = new URLSearchParams();
    form.set('from', from);
    form.set('to', env.WAPPRESS_FORM_TO);
    form.set('subject', payload.subject);
    form.set('text', payload.text);
    form.set('html', payload.html);
    if (payload.replyTo) form.set('h:Reply-To', payload.replyTo);

    resp = await fetch(`https://${apiHost}/v3/${domain}/messages`, {
      method: 'POST',
      headers: {
        'Authorization': `Basic ${auth}`,
        'Content-Type': 'application/x-www-form-urlencoded'
      },
      body: form.toString()
    });
  }

  if (!resp.ok) {
    const errText = await resp.text();
    throw new Error(`Mailgun API error (${resp.status}): ${errText.slice(0, 200)}`);
  }
}

async function sendViaWebhook(env, payload) {
  const webhookUrl = (env.WAPPRESS_FORM_WEBHOOK_URL || '').trim();
  if (!webhookUrl) throw new Error('Webhook URL is not configured');

  const headers = { 'Content-Type': 'application/json' };
  if (env.WAPPRESS_FORM_API_KEY) {
    headers['Authorization'] = `Bearer ${env.WAPPRESS_FORM_API_KEY}`;
  }

  const resp = await fetch(webhookUrl, {
    method: 'POST',
    headers,
    body: JSON.stringify({
      subject: payload.subject,
      reply_to: payload.replyTo,
      page_url: payload.pageUrl,
      submitted_at: payload.submittedAt,
      fields: Object.fromEntries(payload.fields),
      attachments: (payload.attachments || []).map((att) => ({
        field: att.field,
        filename: att.filename,
        content_type: att.contentType,
        size: att.size,
        content_base64: att.base64
      }))
    })
  });

  if (!resp.ok) {
    const errText = await resp.text();
    throw new Error(`Webhook error (${resp.status}): ${errText.slice(0, 200)}`);
  }
}

async function handleFormSubmission(request, env) {
  if (env.WAPPRESS_FORM_ENABLED !== '1') {
    return jsonResponse({ success: false, message: 'Form handler is disabled.' }, 403);
  }

  if (request.method !== 'POST') {
    return jsonResponse({ success: false, message: 'Method not allowed.' }, 405);
  }

  try {
    const { entries: rawEntries, attachments } = await parseSubmission(request);
    if (rawEntries.length > 100) {
      return jsonResponse({ success: false, message: 'Too many form fields.' }, 400);
    }

    const rawMap = Object.fromEntries(rawEntries);

    // Honeypot check: silently succeed to fool spam bots.
    if (rawMap._wappress_hp && String(rawMap._wappress_hp).trim() !== '') {
      return jsonResponse({ success: true, message: env.WAPPRESS_FORM_SUCCESS_MSG || 'Thank you! Your message has been sent.' });
    }

    // Optional Cloudflare Turnstile verification.
    if (env.WAPPRESS_TURNSTILE_SECRET) {
      const token = rawMap['cf-turnstile-response'] || '';
      const ip = request.headers.get('CF-Connecting-IP') || '';
      const valid = await verifyTurnstile(env.WAPPRESS_TURNSTILE_SECRET, token, ip);
      if (!valid) {
        return jsonResponse({ success: false, message: 'Anti-spam verification failed. Please try again.' }, 400);
      }
    }

    const fields = rawEntries.filter(([k, v]) => !isInternalField(k) && String(v).trim() !== '');
    if (fields.length === 0 && attachments.length === 0) {
      return jsonResponse({ success: false, message: 'Please fill out the form before submitting.' }, 400);
    }

    const provider = (env.WAPPRESS_FORM_PROVIDER || 'resend').toLowerCase();
    if (provider !== 'webhook' && (!env.WAPPRESS_FORM_API_KEY || !env.WAPPRESS_FORM_TO || !env.WAPPRESS_FORM_FROM)) {
      return jsonResponse({ success: false, message: 'Form email provider is not fully configured.' }, 500);
    }

    const subject = env.WAPPRESS_FORM_SUBJECT || 'New Form Submission';
    const pageUrl = rawMap._wappress_page_url || request.headers.get('Referer') || '';
    const submittedAt = new Date().toISOString();
    const replyTo = detectReplyTo(fields);
    const { html, text } = buildEmailBodies(fields, { subject, pageUrl, submittedAt });

    const payload = { subject, replyTo, html, text, pageUrl, submittedAt, fields, attachments };

    if (provider === 'brevo') {
      await sendViaBrevo(env, payload);
    } else if (provider === 'mailgun') {
      await sendViaMailgun(env, payload);
    } else if (provider === 'webhook') {
      await sendViaWebhook(env, payload);
    } else {
      await sendViaResend(env, payload);
    }

    return jsonResponse({
      success: true,
      message: env.WAPPRESS_FORM_SUCCESS_MSG || 'Thank you! Your message has been sent.'
    });
  } catch (err) {
    if (err instanceof ValidationError) {
      return jsonResponse({
        success: false,
        message: err.message
      }, 400);
    }
    return jsonResponse({
      success: false,
      message: 'Failed to send message. Please try again later.'
    }, 500);
  }
}

async function handleNotFound(request, env) {
  const mode = (env.WAPPRESS_NOT_FOUND_TYPE || '404').toLowerCase();
  const target = env.WAPPRESS_NOT_FOUND_TARGET || '/404.html';
  const url = new URL(request.url);
  const isAssetExt = /\.(?:js|mjs|css|map|png|jpe?g|gif|webp|avif|svg|ico|bmp|woff2?|ttf|otf|eot|json|xml|txt|pdf|mp4|webm|mp3|wav)$/i.test(url.pathname);

  if ((request.method !== 'GET' && request.method !== 'HEAD') || isAssetExt || !env.ASSETS) {
    return new Response('Not Found', { status: 404 });
  }

  if (mode === 'home') {
    const homeUrl = new URL('/index.html', request.url);
    const homeRes = await env.ASSETS.fetch(new Request(homeUrl, { method: request.method, headers: request.headers }));
    if (homeRes.ok) {
      return new Response(homeRes.body, { status: 200, headers: homeRes.headers });
    }
    return Response.redirect(new URL('/', request.url).toString(), 302);
  }

  if (mode === 'page' && target && target !== '/404.html') {
    const pageUrl = new URL(target, request.url);
    const pageRes = await env.ASSETS.fetch(new Request(pageUrl, { method: request.method, headers: request.headers }));
    if (pageRes.ok) {
      return new Response(pageRes.body, { status: 200, headers: pageRes.headers });
    }
  }

  const notFoundUrl = new URL('/404.html', request.url);
  const notFoundRes = await env.ASSETS.fetch(new Request(notFoundUrl, { method: request.method, headers: request.headers }));
  if (notFoundRes.ok) {
    const headers = new Headers(notFoundRes.headers);
    if (!headers.has('Content-Type')) {
      headers.set('Content-Type', 'text/html; charset=utf-8');
    }
    return new Response(notFoundRes.body, { status: 404, headers });
  }

  return new Response('Not Found', { status: 404 });
}

function isWorkersDevHost(request) {
  try {
    const host = new URL(request.url).hostname.toLowerCase();
    return host === 'workers.dev' || host.endsWith('.workers.dev');
  } catch (_) {
    return false;
  }
}

function applyWorkersDevNoIndex(request, response, env) {
  if (!response || env.WAPPRESS_NOINDEX_WORKERS_DEV !== '1' || !isWorkersDevHost(request)) {
    return response;
  }
  const headers = new Headers(response.headers);
  headers.set('X-Robots-Tag', 'noindex, nofollow');
  return new Response(response.body, {
    status: response.status,
    statusText: response.statusText,
    headers,
  });
}

const R2_IMAGE_EXT_MIME = {
  jpg: 'image/jpeg',
  jpeg: 'image/jpeg',
  png: 'image/png',
  gif: 'image/gif',
  webp: 'image/webp',
  avif: 'image/avif',
  svg: 'image/svg+xml',
  ico: 'image/x-icon',
  bmp: 'image/bmp',
};

function getPathExtension(pathname) {
  const m = String(pathname || '').toLowerCase().match(/\.([a-z0-9]+)$/);
  return m ? m[1] : '';
}

function isR2ImagePath(pathname, env) {
  const ext = getPathExtension(pathname);
  if (!ext) return false;
  if (env && env.WAPPRESS_R2_EXTENSIONS) {
    const allowed = String(env.WAPPRESS_R2_EXTENSIONS).toLowerCase().split(',').map((s) => s.trim()).filter(Boolean);
    return allowed.includes(ext);
  }
  return Boolean(R2_IMAGE_EXT_MIME[ext]);
}

function getR2ObjectKey(pathname, prefix) {
  let cleanPath = String(pathname || '');
  try {
    cleanPath = decodeURIComponent(cleanPath);
  } catch (_) {}
  cleanPath = cleanPath.replace(/^\/+/, '');
  if (!cleanPath || cleanPath.includes('..')) {
    return '';
  }
  const cleanPrefix = String(prefix || '').replace(/^\/+|\/+$/g, '');
  return cleanPrefix ? `${cleanPrefix}/${cleanPath}` : cleanPath;
}

function weakEtagMatches(ifNoneMatch, etag) {
  if (!ifNoneMatch || !etag) return false;
  if (ifNoneMatch.trim() === '*') return true;
  const normalize = (v) => v.trim().replace(/^W\//i, '');
  const target = normalize(etag);
  return ifNoneMatch.split(',').some((tag) => normalize(tag) === target);
}

async function serveFromR2(request, env, ctx) {
  if (!env.WAPPRESS_R2 || env.WAPPRESS_R2_ENABLED !== '1') {
    return null;
  }
  if (request.method !== 'GET' && request.method !== 'HEAD') {
    return null;
  }

  const url = new URL(request.url);
  if (!isR2ImagePath(url.pathname, env)) {
    return null;
  }

  const key = getR2ObjectKey(url.pathname, env.WAPPRESS_R2_PREFIX);
  if (!key) {
    return null;
  }

  const cache = (typeof caches !== 'undefined' && caches.default) ? caches.default : null;
  const cacheKey = new Request(url.toString(), { method: 'GET' });
  const ifNoneMatch = request.headers.get('If-None-Match');

  if (cache && request.method === 'GET') {
    const cached = await cache.match(cacheKey);
    if (cached) {
      if (ifNoneMatch && weakEtagMatches(ifNoneMatch, cached.headers.get('etag'))) {
        return new Response(null, { status: 304, headers: new Headers(cached.headers) });
      }
      return cached;
    }
  }

  const object = request.method === 'HEAD'
    ? await env.WAPPRESS_R2.head(key)
    : await env.WAPPRESS_R2.get(key);

  if (object === null) {
    return null;
  }

  const headers = new Headers();
  if (typeof object.writeHttpMetadata === 'function') {
    object.writeHttpMetadata(headers);
  }
  if (!headers.has('Content-Type')) {
    const ext = getPathExtension(url.pathname);
    headers.set('Content-Type', R2_IMAGE_EXT_MIME[ext] || 'application/octet-stream');
  }
  if (object.httpEtag) {
    headers.set('ETag', object.httpEtag);
  }
  if (!headers.has('Cache-Control')) {
    headers.set(
      'Cache-Control',
      env.WAPPRESS_CACHE_HEADERS === '0'
        ? 'public, max-age=86400'
        : 'public, max-age=31536000, immutable'
    );
  }
  if (Number.isFinite(object.size)) {
    headers.set('Content-Length', String(object.size));
  }
  headers.set('X-WapPress-Asset-Source', 'r2');

  if (ifNoneMatch && object.httpEtag && weakEtagMatches(ifNoneMatch, object.httpEtag)) {
    return new Response(null, { status: 304, headers });
  }

  if (request.method === 'HEAD') {
    return new Response(null, { status: 200, headers });
  }

  const response = new Response(object.body, { status: 200, headers });
  if (cache && ctx && typeof ctx.waitUntil === 'function') {
    ctx.waitUntil(cache.put(cacheKey, response.clone()));
  }

  return response;
}

export default {
  async fetch(request, env, ctx) {
    const url = new URL(request.url);

    if (url.pathname === '/_wappress/form') {
      return applyWorkersDevNoIndex(request, await handleFormSubmission(request, env), env);
    }

    if (env.WAPPRESS_R2 && env.WAPPRESS_R2_ENABLED === '1' && isR2ImagePath(url.pathname, env)) {
      try {
        const r2Res = await serveFromR2(request, env, ctx);
        if (r2Res !== null) {
          return applyWorkersDevNoIndex(request, r2Res, env);
        }
      } catch (_) {}
    }

    try {
      const assetRes = await env.ASSETS.fetch(request);
      if (assetRes.status !== 404) {
        return applyWorkersDevNoIndex(request, assetRes, env);
      }

      const mode = (env.WAPPRESS_NOT_FOUND_TYPE || '404').toLowerCase();
      const contentType = (assetRes.headers.get('content-type') || '').toLowerCase();
      if (mode === '404' && contentType.includes('text/html')) {
        return applyWorkersDevNoIndex(request, assetRes, env);
      }

      return applyWorkersDevNoIndex(request, await handleNotFound(request, env), env);
    } catch (e) {
      try {
        return applyWorkersDevNoIndex(request, await handleNotFound(request, env), env);
      } catch (_) {
        return applyWorkersDevNoIndex(request, new Response('Not Found', { status: 404 }), env);
      }
    }
  }
};
JS;
    }

    /**
     * Send a test email directly from WordPress Admin to verify provider credentials.
     *
     * @return array{message: string}
     * @throws Exception On missing configuration or provider API error.
     */
    public function send_test_email() {
        $provider  = $this->get_provider();
        $api_key   = trim((string) get_option('wappress_forms_api_key', ''));
        $to_email  = trim((string) get_option('wappress_forms_to_email', get_option('admin_email', '')));
        $from      = trim((string) get_option('wappress_forms_from_email', ''));
        $from_name = trim((string) get_option('wappress_forms_from_name', get_bloginfo('name')));
        $subject   = '[WapPress Test] Static Form Handler Verification';
        $html_body = '<p>This is a test email from <strong>WapPress Static Form Handler</strong> (' . esc_html(strtoupper($provider)) . ').</p><p>Your configuration is working correctly!</p>';
        $text_body = 'This is a test email from WapPress Static Form Handler (' . strtoupper($provider) . '). Your configuration is working correctly!';

        if ($provider === 'webhook') {
            $webhook_url = trim((string) get_option('wappress_forms_webhook_url', ''));
            if ($webhook_url === '') {
                throw new Exception('Webhook URL is required.');
            }
            $headers = ['Content-Type' => 'application/json'];
            if ($api_key !== '') {
                $headers['Authorization'] = 'Bearer ' . $api_key;
            }
            $resp = wp_remote_post($webhook_url, [
                'timeout' => 30,
                'headers' => $headers,
                'body'    => wp_json_encode([
                    'test'         => true,
                    'subject'      => $subject,
                    'submitted_at' => gmdate('c'),
                    'fields'       => ['message' => $text_body],
                ]),
            ]);
            $this->assert_http_success($resp, 'Webhook');
            return ['message' => 'Test payload delivered to webhook successfully!'];
        }

        if ($api_key === '') {
            throw new Exception('API Key is required. Please save your settings first.');
        }
        if ($to_email === '' || $from === '') {
            throw new Exception('Recipient (To) Email and Sender (From) Email are required.');
        }

        if ($provider === 'brevo') {
            $to_list = array_map(function ($email) {
                return ['email' => trim($email)];
            }, array_filter(explode(',', $to_email)));

            $resp = wp_remote_post('https://api.brevo.com/v3/smtp/email', [
                'timeout' => 30,
                'headers' => [
                    'api-key'      => $api_key,
                    'Content-Type' => 'application/json',
                ],
                'body'    => wp_json_encode([
                    'sender'      => ['name' => $from_name ?: 'WapPress', 'email' => $from],
                    'to'          => array_values($to_list),
                    'subject'     => $subject,
                    'htmlContent' => $html_body,
                    'textContent' => $text_body,
                ]),
            ]);
            $this->assert_http_success($resp, 'Brevo');
            return ['message' => 'Test email sent via Brevo to ' . $to_email];
        }

        if ($provider === 'mailgun') {
            $domain = trim((string) get_option('wappress_forms_mailgun_domain', ''));
            $region = (string) get_option('wappress_forms_mailgun_region', 'us');
            if ($domain === '') {
                throw new Exception('Mailgun domain is required.');
            }
            $api_host    = ($region === 'eu') ? 'api.eu.mailgun.net' : 'api.mailgun.net';
            $from_header = $from_name !== '' ? "{$from_name} <{$from}>" : $from;

            $resp = wp_remote_post("https://{$api_host}/v3/{$domain}/messages", [
                'timeout' => 30,
                'headers' => [
                    'Authorization' => 'Basic ' . base64_encode('api:' . $api_key),
                ],
                'body'    => [
                    'from'    => $from_header,
                    'to'      => $to_email,
                    'subject' => $subject,
                    'text'    => $text_body,
                    'html'    => $html_body,
                ],
            ]);
            $this->assert_http_success($resp, 'Mailgun');
            return ['message' => 'Test email sent via Mailgun to ' . $to_email];
        }

        // Default: Resend
        $from_header = $from_name !== '' ? "{$from_name} <{$from}>" : $from;
        $to_list     = array_values(array_filter(array_map('trim', explode(',', $to_email))));

        $resp = wp_remote_post('https://api.resend.com/emails', [
            'timeout' => 30,
            'headers' => [
                'Authorization' => 'Bearer ' . $api_key,
                'Content-Type'  => 'application/json',
            ],
            'body'    => wp_json_encode([
                'from'    => $from_header,
                'to'      => $to_list,
                'subject' => $subject,
                'html'    => $html_body,
                'text'    => $text_body,
            ]),
        ]);
        $this->assert_http_success($resp, 'Resend');
        return ['message' => 'Test email sent via Resend to ' . $to_email];
    }

    /**
     * Assert HTTP 2xx response from email provider.
     *
     * @param array|WP_Error $resp     wp_remote_post result.
     * @param string         $provider Provider label.
     * @throws Exception On error.
     */
    private function assert_http_success($resp, $provider) {
        if (is_wp_error($resp)) {
            throw new Exception($provider . ' connection failed: ' . $resp->get_error_message());
        }

        $code = (int) wp_remote_retrieve_response_code($resp);
        if ($code < 200 || $code >= 300) {
            $body = (string) wp_remote_retrieve_body($resp);
            $json = json_decode($body, true);
            $msg  = is_array($json) ? ($json['message'] ?? ($json['error'] ?? $body)) : $body;
            throw new Exception($provider . " API error (HTTP {$code}): " . substr((string) $msg, 0, 250));
        }
    }
}

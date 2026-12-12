<?php
/**
 * includes/tinmce.php — YEI Word-Inspired TinyMCE Cloud Editor
 * ============================================================
 * Loads TinyMCE Cloud (v8) using the central API key in config/tinymce.php
 * and renders a Word 365-inspired document writing workspace for authorized
 * administrators, facilitators, and content managers.
 *
 * Usage:
 *   require_once __DIR__ . '/tinmce.php';
 *   Add class "tinmce" to target <textarea> elements (optional data-upload-subdir="courses|blog|sessions").
 */

if (!defined('TINYMCE_SETUP_INITIALIZED')) {
    define('TINYMCE_SETUP_INITIALIZED', true);
}

require_once __DIR__ . '/../config/tinymce.php';

if (PHP_SAPI !== 'cli' && !defined('TINYMCE_SHUTDOWN_REGISTERED')) {
    define('TINYMCE_SHUTDOWN_REGISTERED', true);

    register_shutdown_function(static function (): void {
        $code = http_response_code();
        if ($code === false || $code === 0 || $code === 204 || $code === 205 || $code >= 300) {
            return;
        }

        $contentType = '';
        $disposition = '';
        foreach (headers_list() as $header) {
            if (stripos($header, 'Content-Type:') === 0) {
                $contentType = trim(substr($header, 13));
            } elseif (stripos($header, 'Content-Disposition:') === 0) {
                $disposition = trim(substr($header, 20));
            }
        }
        if (stripos($disposition, 'attachment') === 0) {
            return;
        }
        if ($contentType !== ''
            && stripos($contentType, 'text/html') !== 0
            && stripos($contentType, 'application/xhtml+xml') !== 0) {
            return;
        }

        // Authorization gate: only signed-in staff/authors get rich-text init
        if (!function_exists('isLoggedIn') || !isLoggedIn()) {
            return;
        }
        $u = function_exists('currentUser') ? currentUser() : null;
        $role = (string)($u['role_slug'] ?? '');
        $canAuthor = in_array($role, ['super_admin', 'director', 'dept_manager'], true)
            || (in_array($role, ['facilitator', 'mentor'], true) && ($u['approval_status'] ?? '') === 'approved');
        if (!$canAuthor) {
            return;
        }

        $configured = function_exists('tinymceIsConfigured') && tinymceIsConfigured();
        $scriptUrl  = function_exists('tinymceScriptUrl') ? tinymceScriptUrl() : '';
        $uploadUrl  = APP_URL . '/tinmce-upload.php';
        $csrfToken  = function_exists('csrfToken') ? csrfToken() : '';

        // Determine context upload folder from current URL
        $reqUri = (string)($_SERVER['REQUEST_URI'] ?? '');
        $subDir = 'resources';
        if (strpos($reqUri, '/courses/') !== false) {
            $subDir = 'courses';
        } elseif (strpos($reqUri, '/blog/') !== false) {
            $subDir = 'blog';
        } elseif (strpos($reqUri, '/sessions/') !== false) {
            $subDir = 'sessions';
        }

        $safeUploadUrl  = json_encode($uploadUrl, JSON_UNESCAPED_SLASHES);
        $safeCsrf       = json_encode($csrfToken);
        $safeSubDir     = json_encode($subDir);
        $maxUploadMb    = function_exists('serverUploadLimitMb') ? (float)serverUploadLimitMb() : 10.0;
        $safeMaxUploadMb = json_encode($maxUploadMb);

        echo <<<CSS
<style>
.yei-word-shell {
  border: 1px solid #cbd5e1;
  border-radius: 10px;
  background: #f3f2f1;
  box-shadow: 0 4px 18px rgba(15, 23, 42, 0.06);
  overflow: hidden;
  margin-bottom: .4rem;
}
.yei-word-ribbon-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: .5rem;
  background: #1F3864;
  color: #ffffff;
  padding: .42rem .85rem;
  font-size: .8rem;
}
.yei-word-ribbon-title {
  font-weight: 600;
  display: flex;
  align-items: center;
  gap: .45rem;
  letter-spacing: .2px;
}
.yei-word-tabs {
  display: flex;
  align-items: center;
  gap: .25rem;
  background: #e9eef5;
  border-bottom: 1px solid #cbd5e1;
  padding: .3rem .6rem;
  overflow-x: auto;
  -webkit-overflow-scrolling: touch;
  scrollbar-width: thin;
}
.yei-word-tab-btn {
  border: 1px solid transparent;
  background: transparent;
  color: #1F3864;
  font-size: .78rem;
  font-weight: 600;
  padding: .25rem .65rem;
  border-radius: 6px;
  white-space: nowrap;
  cursor: pointer;
  transition: background .15s ease, color .15s ease;
}
.yei-word-tab-btn:hover {
  background: rgba(31, 56, 100, 0.08);
}
.yei-word-tab-btn.active {
  background: #ffffff;
  border-color: #cbd5e1;
  color: #1F3864;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.06);
}
.yei-word-shell .tox.tox-tinymce {
  border: 0 !important;
  border-radius: 0 !important;
  max-width: 100% !important;
}
.yei-word-shell .tox .tox-toolbar-overlord,
.yei-word-shell .tox .tox-toolbar__primary {
  background: #faf9f8 !important;
  border-bottom: 1px solid #e2e8f0 !important;
}
.yei-word-shell .tox .tox-edit-area__iframe {
  background: #edf0f5 !important;
}
.yei-word-statusbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: .5rem;
  padding: .32rem .8rem;
  background: #f8fafc;
  border-top: 1px solid #cbd5e1;
  font-size: .75rem;
  color: #475569;
}
.yei-word-status-metrics {
  display: flex;
  align-items: center;
  gap: .9rem;
  flex-wrap: wrap;
}
.yei-word-config-alert {
  background: #fffbeb;
  border: 1px solid #f59e0b;
  color: #78350f;
  border-radius: 8px;
  padding: .65rem .85rem;
  font-size: .84rem;
  margin-bottom: .5rem;
}
@media (max-width: 767.98px) {
  .yei-word-ribbon-header {
    padding: .4rem .65rem;
    font-size: .76rem;
  }
  .yei-word-shell .tox .tox-toolbar__group {
    padding: 0 2px !important;
  }
}
</style>
CSS;

        if (!$configured) {
            echo <<<HTML
<script>
(function () {
  function attachNotice() {
    document.querySelectorAll('textarea.tinmce').forEach(function (ta) {
      if (ta.dataset.yeiNoticeAttached) return;
      ta.dataset.yeiNoticeAttached = '1';
      var box = document.createElement('div');
      box.className = 'yei-word-config-alert';
      box.innerHTML = '<strong>TinyMCE Cloud API key required:</strong> Paste your Tiny Cloud API key in <code>config/tinymce.php</code> (<code>TINYMCE_API_KEY</code>) and register your site domain in Tiny Cloud. Plain text fallback remains active below so you can still save content.';
      ta.parentNode.insertBefore(box, ta);
    });
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', attachNotice);
  } else {
    attachNotice();
  }
})();
</script>
HTML;
            return;
        }

        $safeScriptUrl = htmlspecialchars($scriptUrl, ENT_QUOTES, 'UTF-8');
        echo '<script src="' . $safeScriptUrl . '" referrerpolicy="origin" crossorigin="anonymous"></script>' . "\n";

        echo <<<HTML
<script>
(function () {
  'use strict';
  if (window.__yeiTinyMceLoaderBound) return;
  window.__yeiTinyMceLoaderBound = true;

  var UPLOAD_URL = {$safeUploadUrl};
  var CSRF_TOKEN = {$safeCsrf};
  var DEFAULT_SUBDIR = {$safeSubDir};
  var MAX_UPLOAD_MB = Number({$safeMaxUploadMb}) || 10;

  function getStatsFromHtml(html) {
    var tmp = document.createElement('div');
    tmp.innerHTML = html || '';
    var txt = (tmp.textContent || tmp.innerText || '').replace(/\u00a0/g, ' ').trim();
    var words = txt === '' ? 0 : txt.split(/\s+/).filter(Boolean).length;
    var chars = txt.length;
    return { words: words, chars: chars };
  }

  function wrapTextarea(ta, index) {
    if (ta.closest('.yei-word-shell')) return ta.closest('.yei-word-shell');
    var shell = document.createElement('div');
    shell.className = 'yei-word-shell';

    var header = document.createElement('div');
    header.className = 'yei-word-ribbon-header';
    header.innerHTML =
      '<div class="yei-word-ribbon-title">' +
        '<i class="fa fa-file-word"></i>' +
        '<span>YEI Document Workspace</span>' +
      '</div>' +
      '<div class="d-flex align-items-center gap-2">' +
        '<span class="badge bg-light text-dark">Document Page Layout</span>' +
      '</div>';

    var tabs = document.createElement('div');
    tabs.className = 'yei-word-tabs';
    tabs.setAttribute('role', 'tablist');
    tabs.innerHTML =
      '<button type="button" class="yei-word-tab-btn active" data-yei-tab="all">Home &amp; Full Ribbon</button>' +
      '<button type="button" class="yei-word-tab-btn" data-yei-tab="insert">Insert</button>' +
      '<button type="button" class="yei-word-tab-btn" data-yei-tab="format">Format</button>' +
      '<button type="button" class="yei-word-tab-btn" data-yei-tab="layout">Layout</button>' +
      '<button type="button" class="yei-word-tab-btn" data-yei-tab="review">Review</button>' +
      '<button type="button" class="yei-word-tab-btn" data-yei-tab="view">View</button>';

    var statusBar = document.createElement('div');
    statusBar.className = 'yei-word-statusbar';
    statusBar.innerHTML =
      '<div class="yei-word-status-metrics">' +
        '<span data-yei-wc>Words: 0</span>' +
        '<span data-yei-cc>Characters: 0</span>' +
        '<span data-yei-state class="text-success"><i class="fa fa-circle-check me-1"></i>Ready</span>' +
      '</div>' +
      '<div>' +
        '<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" style="font-size:.73rem;" data-yei-fullscreen>' +
          '<i class="fa fa-expand me-1"></i>Full Screen' +
        '</button>' +
      '</div>';

    ta.parentNode.insertBefore(shell, ta);
    shell.appendChild(header);
    shell.appendChild(tabs);
    shell.appendChild(ta);
    shell.appendChild(statusBar);
    return shell;
  }

  function showLoadFailureNotice() {
    document.querySelectorAll('textarea.tinmce').forEach(function (ta) {
      if (ta.dataset.yeiErrShown) return;
      ta.dataset.yeiErrShown = '1';
      var box = document.createElement('div');
      box.className = 'yei-word-config-alert';
      box.innerHTML = '<strong>TinyMCE Cloud failed to load:</strong> Check your API key in <code>config/tinymce.php</code>, confirm this domain is registered in your Tiny Cloud account, and ensure your browser allows scripts from <code>cdn.tiny.cloud</code>.';
      ta.parentNode.insertBefore(box, ta);
    });
  }

  function initEditors() {
    if (typeof window.tinymce === 'undefined') {
      showLoadFailureNotice();
      return;
    }

    var textareas = document.querySelectorAll('textarea.tinmce');
    if (!textareas.length) return;

    textareas.forEach(function (ta, idx) {
      if (!ta.id) {
        ta.id = 'yei_tinmce_' + idx + '_' + Math.random().toString(36).slice(2, 7);
      }
      if (window.tinymce.get(ta.id) || ta.dataset.yeiTinymceInit === '1') {
        return;
      }
      ta.dataset.yeiTinymceInit = '1';

      // Hidden required textareas trigger Chrome/Edge "not focusable" errors on submit;
      // server-side validation enforces required content safely.
      if (ta.hasAttribute('required')) {
        ta.removeAttribute('required');
        ta.dataset.yeiWasRequired = '1';
      }

      var shell = wrapTextarea(ta, idx);
      var rowsAttr = parseInt(ta.getAttribute('rows') || '10', 10);
      var editorHeight = rowsAttr <= 4 ? 260 : 520;
      var uploadSubdir = ta.getAttribute('data-upload-subdir') || DEFAULT_SUBDIR;

      window.tinymce.init({
        target: ta,
        menubar: 'file edit view insert format tools table',
        branding: false,
        promotion: false,
        statusbar: true,
        elementpath: true,
        resize: true,
        height: editorHeight,
        min_height: 220,
        toolbar_mode: 'wrap',
        toolbar_sticky: false,
        plugins: 'advlist autolink lists link image charmap pagebreak nonbreaking preview anchor searchreplace visualblocks code fullscreen insertdatetime media table wordcount help',
        toolbar: [
          'undo redo | cut copy paste pastetext | blocks fontfamily fontsize | bold italic underline strikethrough | forecolor backcolor | removeformat',
          'alignleft aligncenter alignright alignjustify | outdent indent | lineheight | bullist numlist | link unlink image media table | hr charmap pagebreak | searchreplace preview code fullscreen'
        ],
        font_family_formats: 'Segoe UI=Segoe UI,Calibri,Arial,sans-serif; Calibri=Calibri,Segoe UI,Arial,sans-serif; Arial=arial,helvetica,sans-serif; Georgia=georgia,palatino,serif; Times New Roman=times new roman,times,serif; Verdana=verdana,geneva,sans-serif; Courier New=courier new,courier,monospace',
        font_size_formats: '9pt 10pt 11pt 12pt 14pt 16pt 18pt 20pt 24pt 28pt 36pt',
        line_height_formats: '1 1.15 1.35 1.5 1.75 2',
        block_formats: 'Paragraph=p; Heading 1=h1; Heading 2=h2; Heading 3=h3; Heading 4=h4; Quote=blockquote; Code Block=pre',
        paste_data_images: true,
        automatic_uploads: true,
        media_live_embeds: true,
        file_picker_types: 'image media',
        file_picker_callback: function (callback, value, meta) {
          var input = document.createElement('input');
          input.setAttribute('type', 'file');
          if (meta.filetype === 'media') {
            input.setAttribute('accept', 'video/mp4,video/webm,video/quicktime,video/x-m4v,video/ogg,audio/mpeg,audio/mp4,audio/wav,.mp4,.webm,.mov,.m4v,.ogg,.mp3,.m4a,.wav');
          } else {
            input.setAttribute('accept', 'image/jpeg,image/png,image/gif,image/webp,.jpg,.jpeg,.png,.gif,.webp');
          }
          input.addEventListener('change', function () {
            var file = this.files && this.files[0];
            if (!file) return;
            var maxBytes = MAX_UPLOAD_MB * 1024 * 1024;
            if (maxBytes > 0 && file.size > maxBytes) {
              window.alert('The selected file is ' + (file.size / (1024 * 1024)).toFixed(1) + ' MB, which exceeds this hosting server limit (' + MAX_UPLOAD_MB + ' MB). Please compress the file or paste an external video URL.');
              return;
            }
            var formData = new FormData();
            formData.append('file', file, file.name);
            formData.append('subDir', uploadSubdir);
            formData.append('mediaType', meta.filetype === 'media' ? 'media' : 'image');
            formData.append('csrf_token', CSRF_TOKEN);

            fetch(UPLOAD_URL, {
              method: 'POST',
              body: formData,
              headers: { 'X-CSRF-Token': CSRF_TOKEN },
              credentials: 'same-origin'
            })
            .then(function (resp) {
              return resp.json().catch(function () {
                return { error: 'Server returned an unexpected upload response (HTTP ' + resp.status + ').' };
              });
            })
            .then(function (data) {
              if (!data || data.error || !data.location) {
                window.alert((data && data.error) ? data.error : 'Upload failed.');
                return;
              }
              callback(data.location, { title: file.name });
            })
            .catch(function () {
              window.alert('Network error while uploading media file.');
            });
          });
          input.click();
        },
        video_template_callback: function (data) {
          var src = String(data.source || '').replace(/"/g, '&quot;');
          var w = data.width ? ' width="' + String(data.width).replace(/"/g, '') + '"' : '';
          var h = data.height ? ' height="' + String(data.height).replace(/"/g, '') + '"' : '';
          return '<video controls playsinline preload="metadata"' + w + h + ' style="max-width:100%;height:auto;"><source src="' + src + '"' + (data.sourcemime ? ' type="' + String(data.sourcemime).replace(/"/g, '') + '"' : '') + '></video>';
        },
        relative_urls: false,
        remove_script_host: false,
        convert_urls: false,
        images_upload_handler: function (blobInfo) {
          return new Promise(function (resolve, reject) {
            var formData = new FormData();
            formData.append('file', blobInfo.blob(), blobInfo.filename());
            formData.append('subDir', uploadSubdir);
            fetch(UPLOAD_URL, {
              method: 'POST',
              body: formData,
              headers: { 'X-CSRF-Token': CSRF_TOKEN }
            })
            .then(function (resp) { return resp.json(); })
            .then(function (data) {
              if (!data || data.error || !data.location) {
                reject((data && (data.error || data.message)) || 'Image upload failed.');
                return;
              }
              resolve(data.location);
            })
            .catch(function () {
              reject('Network error while uploading image.');
            });
          });
        },
        content_style: [
          'html { background: #edf0f5; padding: 14px 16px; min-height: 100%; }',
          'body { max-width: 820px; min-height: calc(100% - 28px); margin: 0 auto; padding: 36px 46px; background: #ffffff; border: 1px solid #d4d8df; border-radius: 4px; box-shadow: 0 2px 10px rgba(15, 23, 42, 0.08); font-family: "Segoe UI", Calibri, Arial, sans-serif; font-size: 11pt; line-height: 1.65; color: #1e293b; box-sizing: border-box; }',
          'p { margin: 0 0 10pt; }',
          'h1, h2, h3, h4 { color: #1F3864; margin: 14pt 0 6pt; line-height: 1.3; }',
          'table { border-collapse: collapse; width: 100%; margin: 10pt 0; }',
          'table th, table td { border: 1px solid #cbd5e1; padding: 6px 10px; vertical-align: top; }',
          'table th { background: #f1f5f9; font-weight: 600; }',
          'img { max-width: 100%; height: auto; }',
          'video, audio { max-width: 100%; height: auto; border-radius: 6px; margin: 8pt 0; }',
          'blockquote { border-left: 4px solid #1F3864; margin: 10pt 0; padding: 6pt 12pt; background: #f8fafc; color: #334155; }',
          '@media (max-width: 767.98px) { html { padding: 8px; } body { padding: 18px 16px; } }'
        ].join(' '),
        setup: function (editor) {
          var wcEl = shell.querySelector('[data-yei-wc]');
          var ccEl = shell.querySelector('[data-yei-cc]');
          var stEl = shell.querySelector('[data-yei-state]');
          var fsBtn = shell.querySelector('[data-yei-fullscreen]');

          function updateMetrics() {
            var stats = getStatsFromHtml(editor.getContent());
            if (wcEl) wcEl.textContent = 'Words: ' + stats.words;
            if (ccEl) ccEl.textContent = 'Characters: ' + stats.chars;
          }

          editor.on('init', function () {
            window.tinymceEditor = editor;
            updateMetrics();
            if (ta.form && !ta.form.dataset.yeiTinySubmitBound) {
              ta.form.dataset.yeiTinySubmitBound = '1';
              ta.form.addEventListener('submit', function () {
                if (window.tinymce) window.tinymce.triggerSave();
              });
            }
          });

          editor.on('change input keyup SetContent', function () {
            editor.save();
            updateMetrics();
            if (stEl) {
              stEl.innerHTML = '<i class="fa fa-pen me-1"></i>Edited (ready to save)';
              stEl.className = 'text-primary';
            }
          });

          editor.on('blur', function () {
            editor.save();
          });

          if (fsBtn) {
            fsBtn.addEventListener('click', function () {
              editor.execCommand('mceFullScreen');
            });
          }

          // Wire Word-style ribbon tab quick-actions to real TinyMCE menus/commands
          shell.querySelectorAll('.yei-word-tab-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
              shell.querySelectorAll('.yei-word-tab-btn').forEach(function (b) { b.classList.remove('active'); });
              btn.classList.add('active');
              var tab = btn.getAttribute('data-yei-tab');
              var container = editor.getContainer ? editor.getContainer() : null;
              var openMenu = function (label) {
                if (!container) return;
                var mbtns = container.querySelectorAll('.tox-mbtn');
                mbtns.forEach(function (m) {
                  if ((m.textContent || '').trim().toLowerCase() === label) {
                    m.click();
                  }
                });
              };
              if (tab === 'insert') {
                openMenu('insert');
              } else if (tab === 'format') {
                openMenu('format');
              } else if (tab === 'layout') {
                openMenu('table');
              } else if (tab === 'review') {
                editor.focus();
                editor.execCommand('SearchReplace');
              } else if (tab === 'view') {
                editor.focus();
                editor.execCommand('mcePreview');
              } else {
                editor.focus();
              }
            });
          });
        }
      });
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initEditors);
  } else {
    initEditors();
  }
})();
</script>
HTML;
        echo "\n";
    });
}

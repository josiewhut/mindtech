<?php
// Shared helpers for class material uploads, validation, formatting, and in-browser preview support.

define('MATERIAL_MAX_BYTES', 8 * 1024 * 1024); // 8 MB per file (fits safely within InfinityFree's 10 MB limit)

/**
 * Allowlist of permitted upload extensions mapped to allowed MIME types, display label, previewability, and icon.
 */
function material_allowed_types(): array {
    return [
        'pdf'  => ['mimes' => ['application/pdf', 'application/x-pdf'], 'label' => 'PDF', 'preview' => 'pdf', 'icon' => 'bi-file-earmark-pdf text-danger'],
        'jpg'  => ['mimes' => ['image/jpeg', 'image/pjpeg'], 'label' => 'JPG', 'preview' => 'image', 'icon' => 'bi-file-earmark-image text-primary'],
        'jpeg' => ['mimes' => ['image/jpeg', 'image/pjpeg'], 'label' => 'JPEG', 'preview' => 'image', 'icon' => 'bi-file-earmark-image text-primary'],
        'png'  => ['mimes' => ['image/png'], 'label' => 'PNG', 'preview' => 'image', 'icon' => 'bi-file-earmark-image text-primary'],
        'webp' => ['mimes' => ['image/webp'], 'label' => 'WEBP', 'preview' => 'image', 'icon' => 'bi-file-earmark-image text-primary'],
        'gif'  => ['mimes' => ['image/gif'], 'label' => 'GIF', 'preview' => 'image', 'icon' => 'bi-file-earmark-image text-primary'],
        'txt'  => ['mimes' => ['text/plain'], 'label' => 'TXT', 'preview' => 'text', 'icon' => 'bi-file-earmark-text text-secondary'],
        'csv'  => ['mimes' => ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'], 'label' => 'CSV', 'preview' => 'text', 'icon' => 'bi-filetype-csv text-success'],
        'doc'  => ['mimes' => ['application/msword', 'application/x-ole-storage', 'application/octet-stream'], 'label' => 'DOC', 'preview' => false, 'icon' => 'bi-file-earmark-word text-primary'],
        'docx' => ['mimes' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'], 'label' => 'DOCX', 'preview' => false, 'icon' => 'bi-file-earmark-word text-primary'],
        'ppt'  => ['mimes' => ['application/vnd.ms-powerpoint', 'application/x-ole-storage', 'application/octet-stream'], 'label' => 'PPT', 'preview' => false, 'icon' => 'bi-file-earmark-slides text-warning-emphasis'],
        'pptx' => ['mimes' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream'], 'label' => 'PPTX', 'preview' => false, 'icon' => 'bi-file-earmark-slides text-warning-emphasis'],
        'xls'  => ['mimes' => ['application/vnd.ms-excel', 'application/x-ole-storage', 'application/octet-stream'], 'label' => 'XLS', 'preview' => false, 'icon' => 'bi-file-earmark-excel text-success'],
        'xlsx' => ['mimes' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'], 'label' => 'XLSX', 'preview' => false, 'icon' => 'bi-file-earmark-excel text-success'],
        'zip'  => ['mimes' => ['application/zip', 'application/x-zip-compressed', 'multipart/x-zip', 'application/octet-stream'], 'label' => 'ZIP', 'preview' => false, 'icon' => 'bi-file-earmark-zip text-secondary'],
    ];
}

function material_type_meta(string $filename): array {
    $ext   = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $types = material_allowed_types();
    if (isset($types[$ext])) {
        return $types[$ext] + ['ext' => $ext];
    }
    return [
        'mimes'   => ['application/octet-stream'],
        'label'   => strtoupper($ext ?: 'FILE'),
        'preview' => false,
        'icon'    => 'bi-file-earmark text-secondary',
        'ext'     => $ext,
    ];
}

function material_upload_dir(): string {
    $root = dirname(__DIR__) . '/uploads';
    $dir  = $root . '/materials';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $htaccess = $root . '/.htaccess';
    if (!file_exists($htaccess)) {
        @file_put_contents(
            $htaccess,
            "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n"
        );
    }
    return $dir;
}

function material_format_bytes(int $bytes): string {
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 1) . ' KB';
    }
    return $bytes . ' B';
}

function material_detect_mime(string $tmpPath, string $ext): ?string {
    $types = material_allowed_types();
    if (!isset($types[$ext])) {
        return null;
    }

    $detected = null;
    if (function_exists('finfo_open')) {
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $detected = @finfo_file($finfo, $tmpPath) ?: null;
            finfo_close($finfo);
        }
    } elseif (function_exists('mime_content_type')) {
        $detected = @mime_content_type($tmpPath) ?: null;
    }

    if ($detected === null) {
        return $types[$ext]['mimes'][0];
    }

    $detected = strtolower(trim(explode(';', $detected)[0]));
    if (!in_array($detected, $types[$ext]['mimes'], true)) {
        return null;
    }

    return $detected;
}

/**
 * Renders the shared Bootstrap modal + script used to view PDF, image, and text files inline.
 */
function render_material_preview_modal(): string {
    ob_start();
    ?>
    <div class="modal fade" id="materialPreviewModal" tabindex="-1" aria-labelledby="materialPreviewTitle" aria-hidden="true">
      <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content">
          <div class="modal-header">
            <div>
              <h2 class="modal-title fs-5" id="materialPreviewTitle">File preview</h2>
              <div class="text-secondary small" id="materialPreviewSub"></div>
            </div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body p-0 bg-light" style="min-height: 70vh; display: flex; align-items: center; justify-content: center;">
            <iframe id="materialPreviewFrame" title="File preview" class="w-100 border-0 d-none" style="height: 72vh; background: #fff;"></iframe>
            <div id="materialPreviewImgWrap" class="p-3 text-center d-none w-100">
              <img id="materialPreviewImg" src="" alt="" class="img-fluid rounded shadow-sm" style="max-height: 68vh;">
            </div>
          </div>
          <div class="modal-footer justify-content-between">
            <a id="materialPreviewNewTab" href="#" target="_blank" rel="noopener" class="btn btn-outline-secondary btn-sm">
              <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i> Open in new tab
            </a>
            <div class="d-flex gap-2">
              <a id="materialPreviewDownload" href="#" class="btn btn-primary btn-sm">
                <i class="bi bi-download me-1" aria-hidden="true"></i> Download
              </a>
              <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
          </div>
        </div>
      </div>
    </div>
    <script>
      document.addEventListener('DOMContentLoaded', function () {
        const modalEl = document.getElementById('materialPreviewModal');
        if (!modalEl) return;

        const titleEl  = document.getElementById('materialPreviewTitle');
        const subEl    = document.getElementById('materialPreviewSub');
        const frameEl  = document.getElementById('materialPreviewFrame');
        const imgWrap  = document.getElementById('materialPreviewImgWrap');
        const imgEl    = document.getElementById('materialPreviewImg');
        const newTabEl = document.getElementById('materialPreviewNewTab');
        const dlEl     = document.getElementById('materialPreviewDownload');

        modalEl.addEventListener('show.bs.modal', function (event) {
          const btn = event.relatedTarget;
          if (!btn) return;
          const title   = btn.dataset.title || 'File preview';
          const fileSub = btn.dataset.sub || '';
          const viewUrl = btn.dataset.viewUrl || '#';
          const dlUrl   = btn.dataset.dlUrl || '#';
          const kind    = btn.dataset.previewKind || 'pdf';

          titleEl.textContent = title;
          subEl.textContent   = fileSub;
          newTabEl.href       = viewUrl;
          dlEl.href           = dlUrl;

          if (kind === 'image') {
            frameEl.classList.add('d-none');
            frameEl.src = 'about:blank';
            imgEl.src   = viewUrl;
            imgEl.alt   = title;
            imgWrap.classList.remove('d-none');
          } else {
            imgWrap.classList.add('d-none');
            imgEl.src = '';
            frameEl.src = viewUrl;
            frameEl.classList.remove('d-none');
          }
        });

        modalEl.addEventListener('hidden.bs.modal', function () {
          frameEl.src = 'about:blank';
          imgEl.src   = '';
        });
      });
    </script>
    <?php
    return ob_get_clean();
}

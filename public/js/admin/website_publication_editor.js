(function () {
  "use strict";

  const selector = 'textarea[data-cms-editor="website-publication-body"]';

  function init() {
    const textarea = document.querySelector(selector);
    if (!textarea) {
      return;
    }

    if (textarea.dataset.cmsEditorInitialized === "1") {
      return;
    }
    textarea.dataset.cmsEditorInitialized = "1";

    const localeMap = { de: "de", fr: "fr_FR", es: "es" };
    const docLocale = (document.documentElement.getAttribute("lang") || "").toLowerCase();
    const editorLocale = localeMap[docLocale] || "en";

    const previewUrl = textarea.dataset.previewUrl;
    const previewContainer = document.createElement("div");
    previewContainer.className = "cms-preview";
    previewContainer.innerHTML =
      '<div class="cms-preview__header">Vorschau (wie auf der Website)</div>' +
      '<div class="cms-preview__body" aria-live="polite"></div>';

    const previewBody = previewContainer.querySelector(".cms-preview__body");
    textarea.insertAdjacentElement("afterend", previewContainer);

    function debounce(fn, delayMs) {
      let handle = null;
      return function () {
        if (handle) {
          clearTimeout(handle);
        }
        handle = setTimeout(() => fn.apply(null, arguments), delayMs);
      };
    }

    async function renderPreview(html) {
      if (!previewUrl) {
        return;
      }
      try {
        const response = await fetch(previewUrl, {
          method: "POST",
          headers: {
            "Content-Type": "application/json",
            "X-Requested-With": "XMLHttpRequest",
          },
          body: JSON.stringify({ html }),
        });
        if (!response.ok) {
          previewBody.textContent = "Vorschau konnte nicht geladen werden.";
          return;
        }
        const data = await response.json();
        previewBody.innerHTML = data.html || "";
      } catch (e) {
        previewBody.textContent = "Vorschau konnte nicht geladen werden.";
      }
    }

    const schedulePreview = debounce(renderPreview, 350);

    textarea.addEventListener("input", () => schedulePreview(textarea.value));
    schedulePreview(textarea.value);

    function initTinyMce() {
      if (!window.tinymce) {
        return;
      }

      window.tinymce.init({
        selector,
        license_key: "gpl",
        language: editorLocale,
        language_url:
          editorLocale !== "en" ? `/js/tinymce/langs/${editorLocale}.js` : undefined,
        plugins: "lists link table autoresize code",
        menubar: false,
        toolbar:
          "undo redo | cmsblocks | blocks | bold italic underline | bullist numlist | link table | removeformat | code",
        branding: false,
        promotion: false,
        autoresize_bottom_margin: 16,
        height: 520,
        toolbar_mode: "sliding",
        content_style:
          "body{font-family:system-ui,-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;font-size:16px} a.btn{display:inline-block;padding:.5rem .75rem;border-radius:.25rem;text-decoration:none}",
        style_formats: [
          {
            title: "Buttons",
            items: [
              {
                title: "Button (primär)",
                selector: "a",
                classes: "btn btn-main",
              },
              {
                title: "Button (Outline)",
                selector: "a",
                classes: "btn btn-transparent btn-solid-border",
              },
            ],
          },
        ],
        setup: (editor) => {
          editor.ui.registry.addMenuButton("cmsblocks", {
            text: "Inhaltsblöcke",
            fetch: (callback) => {
              callback([
                {
                  type: "menuitem",
                  text: "Abschnitt (Titel + Text)",
                  onAction: () => editor.insertContent("<h2>Überschrift</h2><p>Text…</p>"),
                },
                {
                  type: "menuitem",
                  text: "Abschnittstitel",
                  onAction: () => editor.insertContent("<h2>Abschnittstitel</h2>"),
                },
                {
                  type: "menuitem",
                  text: "Liste",
                  onAction: () => editor.insertContent("<ul><li>Punkt</li><li>Punkt</li></ul>"),
                },
                {
                  type: "menuitem",
                  text: "Hinweisbox",
                  onAction: () =>
                    editor.insertContent(
                      '<div class="alert alert-info" role="note"><strong>Hinweis:</strong> Text…</div>',
                    ),
                },
                {
                  type: "menuitem",
                  text: "Button (primär)",
                  onAction: () =>
                    editor.insertContent('<p><a class="btn btn-main" href="#">Button-Text</a></p>'),
                },
                {
                  type: "menuitem",
                  text: "Button (Outline)",
                  onAction: () =>
                    editor.insertContent(
                      '<p><a class="btn btn-transparent btn-solid-border" href="#">Button-Text</a></p>',
                    ),
                },
              ]);
            },
          });

          editor.on("init", () => schedulePreview(editor.getContent()));
          editor.on("change keyup setcontent", () => schedulePreview(editor.getContent()));
        },
      });
    }

    const script = document.createElement("script");
    script.src = "/js/tinymce/tinymce.min.js";
    script.referrerPolicy = "origin";
    script.addEventListener("load", initTinyMce);

    if (window.tinymce) {
      initTinyMce();
      return;
    }

    document.head.appendChild(script);
  }

  if (document.readyState === "loading") {
    window.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();


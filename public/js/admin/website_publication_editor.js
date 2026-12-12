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
      '<div class="cms-preview__body cms-content" aria-live="polite"></div>';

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

      const placeholderText = "Text …";

      const blockLibrary = [
        {
          label: "Hero / CTA",
          items: [
            {
              label: "Hero (Titel + Text + Button)",
              html:
                `<div class="cms-hero" role="region"><h2>Überschrift</h2><p>${placeholderText}</p><p><a class="btn btn-main" href="#">Call-to-Action</a></p></div>`,
            },
            {
              label: "CTA Button (primär)",
              html: '<p><a class="btn btn-main" href="#">Button-Text</a></p>',
            },
            {
              label: "CTA Button (Outline)",
              html: '<p><a class="btn btn-transparent btn-solid-border" href="#">Button-Text</a></p>',
            },
          ],
        },
        {
          label: "Infobox",
          items: [
            {
              label: "Hinweisbox (Info)",
              html:
                `<div class="alert alert-info" role="note"><strong>Hinweis:</strong> ${placeholderText}</div>`,
            },
            {
              label: "Hinweisbox (Warnung)",
              html:
                `<div class="alert alert-warning" role="note"><strong>Wichtig:</strong> ${placeholderText}</div>`,
            },
            {
              label: "Hinweisbox (Erfolg)",
              html:
                `<div class="alert alert-success" role="note"><strong>Tipp:</strong> ${placeholderText}</div>`,
            },
          ],
        },
        {
          label: "FAQ",
          items: [
            {
              label: "FAQ (3 Fragen)",
              html:
                `<div class="cms-faq" role="region"><h2>FAQ</h2><h3>Frage 1</h3><p>${placeholderText}</p><h3>Frage 2</h3><p>${placeholderText}</p><h3>Frage 3</h3><p>${placeholderText}</p></div>`,
            },
            {
              label: "FAQ Frage + Antwort",
              html: `<h3>Frage</h3><p>${placeholderText}</p>`,
            },
          ],
        },
        {
          label: "Download",
          items: [
            {
              label: "Download Button",
              html: '<p><a class="btn btn-main" href="#">Download</a></p>',
            },
            {
              label: "Downloads (Liste, mit Typ/Größe)",
              html:
                `<h2>Downloads</h2><ul><li><a href="#">Datei 1</a> (PDF, 1,2 MB)</li><li><a href="#">Datei 2</a> (DOCX, 320 KB)</li><li><a href="#">Datei 3</a> (ZIP, 5,6 MB)</li></ul>`,
            },
          ],
        },
        {
          label: "Grundbausteine",
          items: [
            {
              label: "Abschnitt (Titel + Text)",
              html: `<h2>Überschrift</h2><p>${placeholderText}</p>`,
            },
            {
              label: "Abschnittstitel",
              html: "<h2>Abschnittstitel</h2>",
            },
            {
              label: "Liste",
              html: "<ul><li>Punkt</li><li>Punkt</li></ul>",
            },
          ],
        },
      ];

      window.tinymce.init({
        selector,
        license_key: "gpl",
        language: editorLocale,
        language_url:
          editorLocale !== "en" ? `/js/tinymce/langs/${editorLocale}.js` : undefined,
        plugins: "lists link table autoresize code",
        menubar: false,
        skin: "oxide-dark",
        content_css: ["dark", "/css/admin/website_publication_content.css"],
        toolbar:
          "undo redo | cmsblocks | blocks | bold italic underline | bullist numlist | link table | removeformat | code",
        branding: false,
        promotion: false,
        autoresize_bottom_margin: 16,
        height: 520,
        toolbar_mode: "sliding",
        content_style:
          "body{font-family:system-ui,-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;font-size:16px}",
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
              callback(
                blockLibrary.map((group) => ({
                  type: "nestedmenuitem",
                  text: group.label,
                  getSubmenuItems: () =>
                    group.items.map((item) => ({
                      type: "menuitem",
                      text: item.label,
                      onAction: () => editor.insertContent(item.html),
                    })),
                })),
              );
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


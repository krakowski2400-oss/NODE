const limits = {
  maxFilesPerProduct: 4,
  maxFileSizeMb: 12,
  xmlProductsPerPage: 20
};

const state = {
  source: "manual",
  products: new Map(),
  xmlProducts: [],
  xmlPage: 1,
  selectedXmlIds: new Set(),
  feedToken: null,
  activeJobToken: null,
  nextProductId: 1,
  pollTimer: null,
  isPolling: false,
  isProcessingWorkerStep: false,
  localBrowserWorkerAvailable: true,
  lastHistoryRefresh: 0,
  focusResultsAfterStatus: false
};

const els = {
  form: document.querySelector("#jobForm"),
  productsList: document.querySelector("#productsList"),
  productTemplate: document.querySelector("#productTemplate"),
  addProductBtn: document.querySelector("#addProductBtn"),
  resetBtn: document.querySelector("#resetBtn"),
  sourceTabs: document.querySelectorAll(".source-tab"),
  sourcePanels: document.querySelectorAll("[data-source-panel]"),
  manualPanel: document.querySelector("#manualPanel"),
  xmlPanel: document.querySelector("#xmlPanel"),
  previewXmlBtn: document.querySelector("#previewXmlBtn"),
  xmlUrl: document.querySelector("#xmlUrl"),
  xmlFile: document.querySelector("#xmlFile"),
  xmlSearch: document.querySelector("#xmlSearch"),
  selectVisibleXmlBtn: document.querySelector("#selectVisibleXmlBtn"),
  clearXmlSelectionBtn: document.querySelector("#clearXmlSelectionBtn"),
  xmlSummary: document.querySelector("#xmlSummary"),
  xmlProducts: document.querySelector("#xmlProducts"),
  xmlPagination: document.querySelector("#xmlPagination"),
  xmlPrevPageBtn: document.querySelector("#xmlPrevPageBtn"),
  xmlNextPageBtn: document.querySelector("#xmlNextPageBtn"),
  xmlPageInfo: document.querySelector("#xmlPageInfo"),
  productCount: document.querySelector("#productCount"),
  fileCount: document.querySelector("#fileCount"),
  jobState: document.querySelector("#jobState"),
  progressValue: document.querySelector("#progressValue"),
  progressBar: document.querySelector("#progressBar"),
  jobSteps: document.querySelector("#jobSteps"),
  downloadLink: document.querySelector("#downloadLink"),
  cancelJobBtn: document.querySelector("#cancelJobBtn"),
  resultsBox: document.querySelector("#resultsBox"),
  resultsCount: document.querySelector("#resultsCount"),
  resultsList: document.querySelector("#resultsList"),
  resultPreviewPanel: document.querySelector("#resultPreviewPanel"),
  resultPreviewTitle: document.querySelector("#resultPreviewTitle"),
  resultPreviewInput: document.querySelector("#resultPreviewInput"),
  resultPreviewOutput: document.querySelector("#resultPreviewOutput"),
  resultPreviewOpen: document.querySelector("#resultPreviewOpen"),
  resultPreviewClose: document.querySelector("#resultPreviewClose"),
  refreshJobsBtn: document.querySelector("#refreshJobsBtn"),
  historySearch: document.querySelector("#historySearch"),
  historyList: document.querySelector("#historyList"),
  connectionStatus: document.querySelector("#connectionStatus"),
  jobName: document.querySelector("#jobName"),
  campaignGoal: document.querySelector("#campaignGoal"),
  placement: document.querySelector("#placement"),
  visualStyle: document.querySelector("#visualStyle"),
  scenePreset: document.querySelector("#scenePreset"),
  variantCount: document.querySelector("#variantCount"),
  resolution: document.querySelector("#resolution"),
  imageQuality: document.querySelector("#imageQuality"),
  noAdCopy: document.querySelector("#noAdCopy"),
  copyGrid: document.querySelector("#copyGrid"),
  headline: document.querySelector("#headline"),
  subtitle: document.querySelector("#subtitle"),
  benefit: document.querySelector("#benefit"),
  cta: document.querySelector("#cta"),
  offer: document.querySelector("#offer"),
  brandColors: document.querySelector("#brandColors"),
  consistentSeries: document.querySelector("#consistentSeries"),
  preservePackaging: document.querySelector("#preservePackaging"),
  customInstructions: document.querySelector("#customInstructions"),
  styleReferenceFile: document.querySelector("#styleReferenceFile"),
  brandLogoFile: document.querySelector("#brandLogoFile"),
  summaryProducts: document.querySelector("#summaryProducts"),
  summaryVariants: document.querySelector("#summaryVariants"),
  summaryTotalImages: document.querySelector("#summaryTotalImages"),
  summaryEstimatedCost: document.querySelector("#summaryEstimatedCost"),
  summaryCopyMode: document.querySelector("#summaryCopyMode"),
  summaryReferences: document.querySelector("#summaryReferences"),
  topEstimatedCost: document.querySelector("#topEstimatedCost")
};

const placementConfig = {
  meta_feed: { aspectRatio: "1:1", label: "Meta Feed" },
  meta_story: { aspectRatio: "9:16", label: "Meta Story" },
  google_display: { aspectRatio: "16:9", label: "Google Display" },
  square: { aspectRatio: "1:1", label: "Kwadrat" }
};

const outputPriceUsd1K = {
  square: { low: 0.006, medium: 0.053, high: 0.211 },
  portrait: { low: 0.005, medium: 0.041, high: 0.165 },
  landscape: { low: 0.005, medium: 0.041, high: 0.165 }
};

const imageSizePixels = {
  "1K": {
    square: [1024, 1024],
    portrait: [1024, 1536],
    landscape: [1536, 1024]
  },
  "2K": {
    square: [2048, 2048],
    portrait: [1152, 2048],
    landscape: [2048, 1152]
  },
  "4K": {
    square: [2880, 2880],
    portrait: [2160, 3840],
    landscape: [3840, 2160]
  }
};

const goalPrompts = {
  ctr: "Create scroll-stopping performance ad variants optimized for click-through rate.",
  sales: "Create product-focused sales ad variants with clear value and purchase intent.",
  awareness: "Create polished brand-awareness ad variants with memorable product presence.",
  catalog_test: "Create consistent catalog testing assets that compare products fairly.",
  promo: "Create promotional ad variants with visible offer hierarchy and strong CTA."
};

const mockXmlProducts = [
  {
    item_id: "SKU-1001",
    name: "Krem regenerujący Cashify",
    product_url: "https://sklep.example/produkty/krem-regenerujacy",
    image_urls: ["https://sklep.example/images/krem.jpg"],
    price: "49.99 PLN",
    brand: "Cashify",
    category: "Beauty"
  },
  {
    item_id: "SKU-1002",
    name: "Granola proteinowa kakao",
    product_url: "https://sklep.example/produkty/granola-kakao",
    image_urls: ["https://sklep.example/images/granola.jpg"],
    price: "24.90 PLN",
    brand: "FoodLab",
    category: "Food"
  },
  {
    item_id: "SKU-1003",
    name: "Bluza oversize premium",
    product_url: "https://sklep.example/produkty/bluza-oversize",
    image_urls: ["https://sklep.example/images/bluza.jpg"],
    price: "189.00 PLN",
    brand: "Northwear",
    category: "Fashion"
  }
];

const apiClient = (() => {
  const jobs = new Map();
  const useHttpApi = window.location.protocol === "http:" || window.location.protocol === "https:";
  const statusTimeline = [
    { status: "processing", step: "prepare", progress: 12, label: "Przygotowanie" },
    { status: "processing", step: "upload", progress: 32, label: "Pakowanie" },
    { status: "processing", step: "queue", progress: 48, label: "W kolejce" },
    { status: "processing", step: "generate", progress: 78, label: "Generowanie" },
    { status: "complete", step: "done", progress: 100, label: "Gotowe" }
  ];

  return {
    async previewXml(request) {
      if (useHttpApi) {
        const formData = new FormData();
        if (request.xmlUrl) {
          formData.append("xml_url", request.xmlUrl);
        }
        if (request.xmlFile) {
          formData.append("xml_file", request.xmlFile);
        }

        return postForm("./api/xml/preview", formData);
      }

      await wait(250);

      return {
        feed_token: `feed_${Date.now()}`,
        source: request.xmlUrl ? "url" : "file",
        products: mockXmlProducts
      };
    },

    async startJob(payload) {
      if (useHttpApi) {
        if (payload.source === "manual" || payload.styleReferenceFile || payload.brandLogoFile) {
          return postForm("./api/jobs/start", buildJobFormData(payload));
        }

        return postJson("./api/jobs/start", serializePayloadForApi(payload));
      }

      await wait(250);

      const jobToken = `job_${Date.now()}`;
      jobs.set(jobToken, {
        payload: sanitizePayloadForLog(payload),
        startedAt: Date.now()
      });

      console.info("Mock POST /app/api/jobs/start:", jobs.get(jobToken).payload);

      return {
        job_token: jobToken,
        status: "pending"
      };
    },

    async getStatus(jobToken) {
      if (useHttpApi) {
        return getJson(`./api/jobs/status?token=${encodeURIComponent(jobToken)}`);
      }

      await wait(120);

      const job = jobs.get(jobToken);
      if (!job) {
        return {
          status: "failed",
          progress: 0,
          current_step: "missing",
          label: "Nie znaleziono zadania",
          errors: ["Nie znaleziono mockowanego joba."]
        };
      }

      const elapsed = Date.now() - job.startedAt;
      const index = Math.min(Math.floor(elapsed / 800), statusTimeline.length - 1);
      const current = statusTimeline[index];

      return {
        job_token: jobToken,
        status: current.status,
        current_step: current.step,
        progress: current.progress,
        label: current.label,
        download_url: current.status === "complete" ? `/app/api/jobs/download?token=${jobToken}` : null,
        errors: []
      };
    },

    async processJob(jobToken) {
      if (useHttpApi) {
        return postJson("./api/dev/process", { token: jobToken });
      }

      return { ok: true, job_token: jobToken };
    },

    async cancelJob(jobToken) {
      if (useHttpApi) {
        return postJson("./api/jobs/cancel", { token: jobToken });
      }

      if (jobs.has(jobToken)) {
        jobs.delete(jobToken);
      }

      return {
        job_token: jobToken,
        status: "cancelled"
      };
    },

    async listJobs() {
      if (useHttpApi) {
        return getJson("./api/jobs/list?limit=12");
      }

      const mockJobs = Array.from(jobs.keys()).reverse().map((jobToken) => ({
        job_token: jobToken,
        source: "manual",
        status: "processing",
        current_step: "generate",
        progress: 78,
        products_count: 1,
        output_files_count: 0,
        created_at: new Date().toISOString(),
        download_url: null
      }));

      return { jobs: mockJobs };
    },

    async download(jobToken) {
      if (useHttpApi) {
        return `./api/jobs/download?token=${encodeURIComponent(jobToken)}`;
      }

      return `/app/api/jobs/download?token=${jobToken}`;
    }
  };
})();

async function postJson(url, payload) {
  const response = await fetch(url, {
    method: "POST",
    headers: {
      "Content-Type": "application/json"
    },
    body: JSON.stringify(payload)
  });

  return parseApiResponse(response);
}

async function postForm(url, formData) {
  const response = await fetch(url, {
    method: "POST",
    body: formData
  });

  return parseApiResponse(response);
}

async function getJson(url) {
  const response = await fetch(url, {
    method: "GET"
  });

  return parseApiResponse(response);
}

async function parseApiResponse(response) {
  const data = await response.json().catch(() => ({}));
  if (!response.ok) {
    throw new Error(data.message || "Błąd API.");
  }

  return data;
}

function wait(ms) {
  return new Promise((resolve) => window.setTimeout(resolve, ms));
}

function pluralize(count, one, few, many) {
  const abs = Math.abs(count);
  const mod10 = abs % 10;
  const mod100 = abs % 100;
  const form = count === 1
    ? one
    : mod10 >= 2 && mod10 <= 4 && !(mod100 >= 12 && mod100 <= 14)
      ? few
      : many;

  return `${count} ${form}`;
}

function serializePayloadForApi(payload) {
  return {
    ...payload,
    products: payload.products.map((product) => ({
      ...product,
      files: product.files ? product.files.map((file) => ({
        name: file.name,
        size: file.size,
        type: file.type
      })) : undefined
    }))
  };
}

function buildJobFormData(payload) {
  const formData = new FormData();
  const products = payload.products.map((product, productIndex) => {
    const files = product.files ? product.files.map((file, fileIndex) => {
      formData.append(`product_${productIndex}_file_${fileIndex}`, file, file.name);

      return {
        field: `product_${productIndex}_file_${fileIndex}`,
        name: file.name,
        size: file.size,
        type: file.type
      };
    }) : undefined;

    return {
      ...product,
      files
    };
  });

  if (payload.styleReferenceFile) {
    formData.append("style_reference_file", payload.styleReferenceFile, payload.styleReferenceFile.name);
  }
  if (payload.brandLogoFile) {
    formData.append("brand_logo_file", payload.brandLogoFile, payload.brandLogoFile.name);
  }

  formData.append("payload_json", JSON.stringify({
    ...payload,
    styleReferenceFile: undefined,
    brandLogoFile: undefined,
    products
  }));

  return formData;
}

function sanitizePayloadForLog(payload) {
  return serializePayloadForApi(payload);
}

function createProduct() {
  const id = `product_${state.nextProductId++}`;
  const fragment = els.productTemplate.content.cloneNode(true);
  const card = fragment.querySelector(".product-card");
  const nameInput = fragment.querySelector(".product-name");
  const descriptionInput = fragment.querySelector(".product-description");
  const fileInput = fragment.querySelector(".product-files");
  const previewGrid = fragment.querySelector(".preview-grid");
  const removeButton = fragment.querySelector(".remove-button");

  card.dataset.productId = id;
  nameInput.value = `Produkt ${state.products.size + 1}`;

  state.products.set(id, {
    id,
    name: nameInput.value,
    description: "",
    files: []
  });

  nameInput.addEventListener("input", () => {
    const product = state.products.get(id);
    product.name = nameInput.value.trim();
  });

  descriptionInput.addEventListener("input", () => {
    const product = state.products.get(id);
    product.description = descriptionInput.value.trim();
  });

  fileInput.addEventListener("change", () => {
    handleFiles(id, Array.from(fileInput.files), previewGrid);
    fileInput.value = "";
  });

  removeButton.addEventListener("click", () => {
    if (state.products.size === 1) {
      showStatus("Minimum 1 produkt", "Ograniczenie");
      return;
    }
    state.products.delete(id);
    card.remove();
    updateCounters();
  });

  els.productsList.appendChild(fragment);
  updateCounters();
}

function handleFiles(productId, incomingFiles, previewGrid) {
  const product = state.products.get(productId);
  const accepted = incomingFiles.filter((file) => {
    const validType = file.type.startsWith("image/");
    const validSize = file.size <= limits.maxFileSizeMb * 1024 * 1024;
    return validType && validSize;
  });

  const nextFiles = [...product.files, ...accepted].slice(0, limits.maxFilesPerProduct);
  product.files = nextFiles;
  renderPreviews(product, previewGrid);
  updateCounters();

  if (accepted.length !== incomingFiles.length) {
    showStatus("Część plików pominięto", "Walidacja");
  }
}

function renderPreviews(product, previewGrid) {
  previewGrid.innerHTML = "";

  product.files.forEach((file) => {
    const url = URL.createObjectURL(file);
    const item = document.createElement("div");
    const image = document.createElement("img");
    const label = document.createElement("span");

    item.className = "preview";
    image.src = url;
    image.alt = file.name;
    image.onload = () => URL.revokeObjectURL(url);
    label.textContent = file.name;

    item.append(image, label);
    previewGrid.appendChild(item);
  });
}

function collectPayload() {
  const placement = placementConfig[els.placement.value];
  const productSource = collectProductSource();
  const noAdCopy = els.noAdCopy.checked;

  return {
    source: state.source,
    jobName: els.jobName.value.trim(),
    creativeBrief: {
      campaignGoal: els.campaignGoal.value,
      goalInstruction: goalPrompts[els.campaignGoal.value],
      placement: els.placement.value,
      placementLabel: placement.label,
      aspectRatio: placement.aspectRatio,
      visualStyle: els.visualStyle.value,
      scenePreset: els.scenePreset.value,
      variantCount: Number(els.variantCount.value),
      resolution: els.resolution.value,
      imageQuality: els.imageQuality.value,
      noAdCopy,
      headline: noAdCopy ? "" : els.headline.value.trim(),
      subtitle: noAdCopy ? "" : els.subtitle.value.trim(),
      benefit: noAdCopy ? "" : els.benefit.value.trim(),
      cta: noAdCopy ? "" : els.cta.value.trim(),
      offer: noAdCopy ? "" : els.offer.value.trim(),
      brandColors: els.brandColors.value.trim(),
      consistentSeries: els.consistentSeries.checked,
      preservePackaging: els.preservePackaging.checked,
      customInstructions: els.customInstructions.value.trim(),
      styleReference: getFileMeta(els.styleReferenceFile),
      brandLogo: getFileMeta(els.brandLogoFile)
    },
    styleReferenceFile: els.styleReferenceFile.files[0] || null,
    brandLogoFile: els.brandLogoFile.files[0] || null,
    ...productSource
  };
}

function collectProductSource() {
  if (state.source === "xml") {
    const selectedProductIds = Array.from(state.selectedXmlIds);
    return {
      feedToken: state.feedToken,
      selectedProductIds,
      products: state.xmlProducts.filter((product) => state.selectedXmlIds.has(xmlProductKey(product)))
    };
  }

  return {
    products: Array.from(state.products.values()).map((product) => ({
      id: product.id,
      name: product.name || "Produkt",
      description: product.description || "",
      files: product.files
    }))
  };
}

function validatePayload(payload) {
  const brief = payload.creativeBrief;
  const styleReferenceFile = payload.styleReferenceFile;
  const brandLogoFile = payload.brandLogoFile;

  if (styleReferenceFile) {
    if (!styleReferenceFile.type.startsWith("image/")) {
      return "Referencja stylu musi być plikiem graficznym.";
    }

    if (styleReferenceFile.size > limits.maxFileSizeMb * 1024 * 1024) {
      return `Referencja stylu przekracza limit ${limits.maxFileSizeMb} MB.`;
    }
  }
  if (brandLogoFile) {
    if (!brandLogoFile.type.startsWith("image/")) {
      return "Logo marki musi być plikiem graficznym.";
    }

    if (brandLogoFile.size > limits.maxFileSizeMb * 1024 * 1024) {
      return `Logo marki przekracza limit ${limits.maxFileSizeMb} MB.`;
    }
  }

  if (payload.source === "xml") {
    if (!payload.feedToken) {
      return "Najpierw wczytaj feed XML.";
    }

    if (payload.selectedProductIds.length === 0) {
      return "Wybierz przynajmniej jeden produkt z feedu.";
    }

    return "";
  }

  const emptyProduct = payload.products.find((product) => product.files.length === 0);
  if (emptyProduct) {
    return `Dodaj przynajmniej jedno zdjęcie dla: ${emptyProduct.name}.`;
  }

  return "";
}

async function startJobFlow(payload) {
  clearInterval(state.pollTimer);
  state.localBrowserWorkerAvailable = true;
  state.isPolling = false;
  state.isProcessingWorkerStep = false;
  els.downloadLink.hidden = true;
  els.downloadLink.href = "#";
  els.form.classList.add("is-busy");
  setProgress(0, "Start", "");
  els.connectionStatus.textContent = "Tworzenie joba";

  try {
    const response = await apiClient.startJob(payload);
    state.activeJobToken = response.job_token;
    els.connectionStatus.textContent = response.job_token;
    els.cancelJobBtn.hidden = false;
    pollJobStatus(response.job_token);
  } catch (error) {
    els.form.classList.remove("is-busy");
    showStatus(error.message || "Nie udało się utworzyć zadania.", "Błąd");
    console.error(error);
  }
}

function pollJobStatus(jobToken) {
  clearInterval(state.pollTimer);
  state.isPolling = false;

  const tick = async () => {
    if (state.isPolling) {
      return;
    }

    state.isPolling = true;
    try {
      if (state.localBrowserWorkerAvailable && !state.isProcessingWorkerStep) {
        state.isProcessingWorkerStep = true;
        try {
          await apiClient.processJob(jobToken);
        } catch (workerError) {
          state.localBrowserWorkerAvailable = false;
          console.info("Lokalny worker z przeglądarki niedostępny:", workerError.message);
        } finally {
          state.isProcessingWorkerStep = false;
        }
      }

      const status = await apiClient.getStatus(jobToken);
      setProgress(status.progress, status.label, status.current_step);
      renderResults(status);
      if (!status.download_url || !["complete", "failed", "cancelled"].includes(status.status)) {
        els.downloadLink.hidden = true;
        els.downloadLink.href = "#";
      }

      if (["complete", "failed", "cancelled"].includes(status.status)) {
        clearInterval(state.pollTimer);
        els.form.classList.remove("is-busy");
        els.cancelJobBtn.hidden = true;
        els.connectionStatus.textContent = status.status === "complete"
          ? "Gotowe do pobrania"
          : status.status === "cancelled"
            ? "Anulowano"
            : "Błąd joba";
        if (status.download_url) {
          els.downloadLink.href = status.download_url;
          els.downloadLink.hidden = false;
        } else {
          els.downloadLink.hidden = true;
          els.downloadLink.href = "#";
        }
        refreshJobHistory(true);
      }
    } catch (error) {
      clearInterval(state.pollTimer);
      els.form.classList.remove("is-busy");
      els.cancelJobBtn.hidden = true;
      showStatus(error.message || "Nie udało się pobrać statusu zadania.", "Błąd");
      console.error(error);
    } finally {
      state.isPolling = false;
    }
  };

  tick();
  state.pollTimer = setInterval(tick, 900);
}

async function cancelActiveJob() {
  if (!state.activeJobToken) {
    return;
  }

  try {
    const response = await apiClient.cancelJob(state.activeJobToken);
    clearInterval(state.pollTimer);
    els.form.classList.remove("is-busy");
    els.cancelJobBtn.hidden = true;
    setProgress(0, "Anulowano", "failed");
    els.connectionStatus.textContent = response.status === "cancelled" ? "Anulowano" : response.status;
    if (response.download_url) {
      els.downloadLink.href = response.download_url;
      els.downloadLink.hidden = false;
      refreshJobHistory(true);
    }
  } catch (error) {
    showStatus(error.message || "Nie udało się anulować joba.", "Błąd");
    console.error(error);
  }
}

function renderResults(status) {
  const outputFiles = (status.files || []).filter((file) => file.type === "output");
  const inputFiles = (status.files || []).filter((file) => file.type === "input");
  const items = status.items || [];
  const jobErrors = status.errors || [];

  if (outputFiles.length === 0 && items.length === 0 && jobErrors.length === 0) {
    els.resultsBox.hidden = true;
    els.resultsList.innerHTML = "";
    els.resultsCount.textContent = "0";
    return;
  }

  els.resultsBox.hidden = false;
  els.resultsCount.textContent = String(outputFiles.length);
  els.resultsList.innerHTML = "";
  if (state.focusResultsAfterStatus) {
    state.focusResultsAfterStatus = false;
    els.resultsBox.scrollIntoView({ behavior: "smooth", block: "start" });
  }

  jobErrors.forEach((error) => {
    const row = document.createElement("div");
    const title = document.createElement("strong");
    const meta = document.createElement("span");

    row.className = "result-item";
    title.textContent = "Błąd zadania";
    meta.textContent = error.message || String(error);
    row.append(title, meta);
    els.resultsList.appendChild(row);
  });

  items.forEach((item) => {
    const row = document.createElement("div");
    const title = document.createElement("strong");
    const meta = document.createElement("span");
    const badge = document.createElement("small");
    const itemOutputs = outputFiles.filter((file) => {
      const resultOutputs = item.result && item.result.outputs ? item.result.outputs : [];
      return resultOutputs.some((output) => output.path === file.path);
    });
    const itemInputs = item.input_files || inputFiles.filter((file) => file.job_item_id === item.id);

    row.className = "result-item";
    title.textContent = item.product_name;
    meta.textContent = item.error_message
      ? `${item.status} · ${item.error_message}`
      : `${item.status} · ${pluralize(itemInputs.length, "plik wejściowy", "pliki wejściowe", "plików wejściowych")} · ${pluralize(itemOutputs.length, "wynik", "wyniki", "wyników")}`;
    badge.className = item.error_message ? "status-badge is-error" : "status-badge";
    badge.textContent = statusLabel(item.status);

    row.append(title, badge, meta);

    if (itemOutputs.length > 0) {
      const grid = document.createElement("div");
      grid.className = "result-output-grid";

      itemOutputs.forEach((file) => {
        const previewLink = document.createElement("a");
        const image = document.createElement("img");
        const actions = document.createElement("div");
        const showButton = document.createElement("button");
        const downloadLink = document.createElement("a");
        const inputPreview = itemInputs[0] ? itemInputs[0].preview_url : "";
        const outputPreview = file.preview_url || file.path;

        previewLink.href = outputPreview;
        previewLink.target = "_blank";
        previewLink.rel = "noreferrer";
        image.src = outputPreview;
        image.alt = file.original_name || item.product_name;
        image.loading = "lazy";
        previewLink.appendChild(image);
        grid.appendChild(previewLink);

        actions.className = "result-output-actions";
        showButton.type = "button";
        showButton.textContent = "Porównaj";
        showButton.addEventListener("click", () => {
          showResultPreview({
            productName: item.product_name,
            inputUrl: inputPreview,
            outputUrl: outputPreview,
            outputName: file.original_name || file.filename || "kreacja.png"
          });
        });
        downloadLink.href = outputPreview;
        downloadLink.target = "_blank";
        downloadLink.rel = "noreferrer";
        downloadLink.textContent = "PNG";
        actions.append(showButton, downloadLink);
        grid.appendChild(actions);
      });

      row.appendChild(grid);
    }

    els.resultsList.appendChild(row);
  });
}

function showResultPreview({ productName, inputUrl, outputUrl, outputName }) {
  els.resultPreviewTitle.textContent = productName;
  els.resultPreviewOutput.src = outputUrl;
  els.resultPreviewOutput.alt = outputName;
  els.resultPreviewOpen.href = outputUrl;

  if (inputUrl) {
    els.resultPreviewInput.src = inputUrl;
    els.resultPreviewInput.hidden = false;
  } else {
    els.resultPreviewInput.removeAttribute("src");
    els.resultPreviewInput.hidden = true;
  }

  els.resultPreviewPanel.hidden = false;
  els.resultPreviewPanel.scrollIntoView({ behavior: "smooth", block: "start" });
}

function hideResultPreview() {
  els.resultPreviewPanel.hidden = true;
  els.resultPreviewInput.removeAttribute("src");
  els.resultPreviewOutput.removeAttribute("src");
  els.resultPreviewOpen.href = "#";
}

function statusLabel(status) {
  const labels = {
    pending: "Oczekuje",
    processing: "W trakcie",
    complete: "Gotowe",
    failed: "Błąd",
    cancelled: "Anulowano"
  };

  return labels[status] || status;
}

async function refreshJobHistory(force = false) {
  if (!els.historyList) {
    return;
  }

  const now = Date.now();
  if (!force && now - state.lastHistoryRefresh < 2500) {
    return;
  }
  state.lastHistoryRefresh = now;

  try {
    const response = await apiClient.listJobs();
    renderJobHistory(response.jobs || []);
  } catch (error) {
    console.error(error);
  }
}

function renderJobHistory(jobs) {
  els.historyList.innerHTML = "";
  const query = normalizeSearch(els.historySearch ? els.historySearch.value : "");
  const filteredJobs = query
    ? jobs.filter((job) => [
        job.job_name,
        job.job_token,
        job.source,
        job.status,
        job.current_step
      ].filter(Boolean).some((value) => normalizeSearch(String(value)).includes(query)))
    : jobs;

  if (filteredJobs.length === 0) {
    const empty = document.createElement("div");
    empty.className = "history-item";
    empty.textContent = query ? "Brak zadań pasujących do wyszukiwania." : "Brak zapisanych zadań.";
    els.historyList.appendChild(empty);
    return;
  }

  filteredJobs.forEach((job) => {
    const row = document.createElement("div");
    const title = document.createElement("strong");
    const meta = document.createElement("span");
    const openButton = document.createElement("button");

    row.className = "history-item";
    title.textContent = job.job_name || job.job_token;
    meta.textContent = `${job.status} · ${job.products_count} produktów · ${job.output_files_count} wyników`;
    if (job.job_name) {
      meta.textContent += ` · ${job.job_token}`;
    }
    openButton.type = "button";
    openButton.textContent = job.download_url ? "Pokaż / pobierz" : "Pokaż status";
    openButton.addEventListener("click", () => {
      state.activeJobToken = job.job_token;
      state.focusResultsAfterStatus = true;
      els.connectionStatus.textContent = job.job_token;
      els.downloadLink.hidden = true;
      pollJobStatus(job.job_token);
    });

    row.append(title, meta, openButton);
    els.historyList.appendChild(row);
  });
}

function setProgress(percent, stateLabel, activeStep) {
  els.progressBar.style.width = `${percent}%`;
  els.progressValue.textContent = `${percent}%`;
  els.jobState.textContent = stateLabel;

  els.jobSteps.querySelectorAll("li").forEach((item) => {
    item.classList.remove("is-active", "is-done");
    const step = item.dataset.step;
    const order = ["prepare", "upload", "queue", "generate", "done"];
    if (activeStep === "pending" && step === "prepare") {
      item.classList.add("is-active");
    }
    if (step === activeStep) {
      item.classList.add("is-active");
    }
    if (order.indexOf(step) < order.indexOf(activeStep)) {
      item.classList.add("is-done");
    }
  });
}

function showStatus(message, label = "Info") {
  els.connectionStatus.textContent = label;
  els.jobState.textContent = message;
}

function updateCounters() {
  const productsCount = state.source === "xml" ? state.selectedXmlIds.size : state.products.size;
  const totalFiles = state.source === "xml"
    ? state.xmlProducts.filter((product) => state.selectedXmlIds.has(xmlProductKey(product))).reduce((sum, product) => sum + product.image_urls.length, 0)
    : Array.from(state.products.values()).reduce((sum, product) => sum + product.files.length, 0);
  const styleReferenceCount = els.styleReferenceFile.files.length > 0 ? 1 : 0;
  const brandLogoCount = els.brandLogoFile.files.length > 0 ? 1 : 0;

  els.productCount.textContent = String(productsCount);
  els.fileCount.textContent = String(totalFiles + styleReferenceCount + brandLogoCount);
  updateSummary(productsCount);
}

function updateSummary(productsCount = null) {
  const selectedProductsCount = productsCount ?? (state.source === "xml" ? state.selectedXmlIds.size : state.products.size);
  const variantCount = Number(els.variantCount.value) || 1;
  const totalImages = selectedProductsCount * variantCount;
  const estimatedCost = estimateOutputCost(totalImages);
  const hasCopyFields = [
    els.headline.value.trim(),
    els.subtitle.value.trim(),
    els.benefit.value.trim(),
    els.cta.value.trim(),
    els.offer.value.trim()
  ].some(Boolean);
  const references = ["Produkt"];

  if (els.styleReferenceFile.files.length > 0) {
    references.push("Styl");
  }
  if (els.brandLogoFile.files.length > 0) {
    references.push("Logo");
  }

  els.summaryProducts.textContent = String(selectedProductsCount);
  els.summaryVariants.textContent = String(variantCount);
  els.summaryTotalImages.textContent = String(totalImages);
  els.summaryEstimatedCost.textContent = `od ${formatUsd(estimatedCost)}`;
  if (els.topEstimatedCost) {
    els.topEstimatedCost.textContent = formatUsd(estimatedCost);
  }
  els.summaryCopyMode.textContent = els.noAdCopy.checked
    ? "Bez tekstu"
    : hasCopyFields
      ? "Z tekstem"
      : "Bez wpisanego copy";
  els.summaryReferences.textContent = references.join(" + ");
}

function estimateOutputCost(totalImages) {
  const resolution = els.resolution.value || "1K";
  const quality = els.imageQuality.value || "medium";
  const orientation = currentImageOrientation();
  const basePrice = outputPriceUsd1K[orientation]?.[quality] ?? outputPriceUsd1K.square.medium;
  const basePixels = imageSizePixels["1K"][orientation][0] * imageSizePixels["1K"][orientation][1];
  const selectedPixels = imageSizePixels[resolution][orientation][0] * imageSizePixels[resolution][orientation][1];
  const sizeMultiplier = selectedPixels / basePixels;

  return totalImages * basePrice * sizeMultiplier;
}

function currentImageOrientation() {
  if (els.placement.value === "meta_story") {
    return "portrait";
  }
  if (els.placement.value === "google_display") {
    return "landscape";
  }
  return "square";
}

function formatUsd(value) {
  if (value <= 0) {
    return "$0.00";
  }

  return new Intl.NumberFormat("en-US", {
    style: "currency",
    currency: "USD",
    minimumFractionDigits: value < 0.1 ? 3 : 2,
    maximumFractionDigits: value < 0.1 ? 3 : 2
  }).format(value);
}

function syncCopyMode() {
  const noAdCopy = els.noAdCopy.checked;
  [els.headline, els.subtitle, els.benefit, els.cta, els.offer].forEach((input) => {
    input.disabled = noAdCopy;
  });
  els.copyGrid.classList.toggle("is-disabled", noAdCopy);
  updateSummary();
}

function resetApp() {
  clearInterval(state.pollTimer);
  state.products.clear();
  state.xmlProducts = [];
  state.xmlPage = 1;
  state.selectedXmlIds.clear();
  state.feedToken = null;
  state.activeJobToken = null;
  state.isPolling = false;
  state.isProcessingWorkerStep = false;
  state.localBrowserWorkerAvailable = true;
  state.focusResultsAfterStatus = false;
  state.nextProductId = 1;
  els.productsList.innerHTML = "";
  els.xmlProducts.innerHTML = "";
  els.xmlSummary.textContent = "Najpierw wczytaj feed, potem wybierz produkty do generowania.";
  els.xmlUrl.value = "";
  els.xmlFile.value = "";
  els.styleReferenceFile.value = "";
  els.brandLogoFile.value = "";
  els.jobName.value = "";
  els.noAdCopy.checked = false;
  els.xmlSearch.value = "";
  els.form.classList.remove("is-busy");
  els.downloadLink.hidden = true;
  els.downloadLink.href = "#";
  els.cancelJobBtn.hidden = true;
  els.resultsBox.hidden = true;
  els.resultsList.innerHTML = "";
  els.resultsCount.textContent = "0";
  hideResultPreview();
  setProgress(0, "Gotowy", "");
  els.connectionStatus.textContent = "Tryb lokalny";
  createProduct();
  setSource("manual");
  syncCopyMode();
  refreshJobHistory();
}

function setSource(source) {
  state.source = source;

  els.sourceTabs.forEach((tab) => {
    tab.classList.toggle("is-active", tab.dataset.source === source);
  });

  els.sourcePanels.forEach((panel) => {
    panel.classList.toggle("is-active", panel.dataset.sourcePanel === source);
  });

  els.addProductBtn.style.display = source === "manual" ? "inline-grid" : "none";
  updateCounters();
}

async function previewXmlFeed() {
  const hasUrl = els.xmlUrl.value.trim().length > 0;
  const hasFile = els.xmlFile.files.length > 0;

  if (!hasUrl && !hasFile) {
    showStatus("Podaj URL feedu albo wybierz plik XML.", "XML");
    return;
  }

  els.previewXmlBtn.disabled = true;
  showStatus("Wczytywanie feedu", "XML");

  try {
    const response = await apiClient.previewXml({
      xmlUrl: els.xmlUrl.value.trim(),
      xmlFile: els.xmlFile.files[0] || null
    });

    state.feedToken = response.feed_token;
    state.xmlProducts = response.products;
    state.xmlPage = 1;
    state.selectedXmlIds = new Set(response.products.slice(0, 1).map((product) => xmlProductKey(product)));
    renderXmlProducts();
    updateCounters();
    showStatus("Feed wczytany", "XML");
  } catch (error) {
    showStatus(error.message || "Nie udało się wczytać feedu.", "Błąd");
    console.error(error);
  } finally {
    els.previewXmlBtn.disabled = false;
  }
}

function renderXmlProducts() {
  els.xmlProducts.innerHTML = "";
  const visibleProducts = getFilteredXmlProducts();
  const totalPages = Math.max(1, Math.ceil(visibleProducts.length / limits.xmlProductsPerPage));
  state.xmlPage = Math.min(Math.max(1, state.xmlPage), totalPages);
  const startIndex = (state.xmlPage - 1) * limits.xmlProductsPerPage;
  const pageProducts = visibleProducts.slice(startIndex, startIndex + limits.xmlProductsPerPage);
  const rangeStart = visibleProducts.length === 0 ? 0 : startIndex + 1;
  const rangeEnd = Math.min(startIndex + limits.xmlProductsPerPage, visibleProducts.length);
  els.xmlSummary.textContent = `Wczytano ${pluralize(state.xmlProducts.length, "produkt", "produkty", "produktów")}. Wybrano ${pluralize(state.selectedXmlIds.size, "produkt", "produkty", "produktów")}. Widoczne: ${visibleProducts.length}. Pokazuję ${rangeStart}-${rangeEnd}.`;
  updateXmlPagination(totalPages, visibleProducts.length);

  pageProducts.forEach((product) => {
    const productKey = xmlProductKey(product);
    const row = document.createElement("label");
    const checkbox = document.createElement("input");
    const thumb = document.createElement("img");
    const body = document.createElement("div");
    const content = document.createElement("span");
    const meta = document.createElement("small");
    const badge = document.createElement("small");
    const link = document.createElement("a");

    row.className = "xml-product-row";
    row.classList.toggle("is-muted", !state.selectedXmlIds.has(productKey));
    checkbox.type = "checkbox";
    checkbox.checked = state.selectedXmlIds.has(productKey);
    checkbox.addEventListener("change", () => {
      if (checkbox.checked) {
        state.selectedXmlIds.add(productKey);
      } else {
        state.selectedXmlIds.delete(productKey);
      }
      updateCounters();
      renderXmlProducts();
    });

    if (product.image_urls && product.image_urls[0]) {
      thumb.src = product.image_urls[0];
      thumb.alt = product.name;
      thumb.loading = "lazy";
      thumb.addEventListener("error", () => {
        thumb.hidden = true;
      });
    } else {
      thumb.hidden = true;
    }

    body.className = "xml-product-body";
    content.textContent = product.name;
    meta.textContent = [
      product.source_item_id || product.item_id,
      product.price,
      product.brand,
      product.category,
      pluralize(product.image_urls.length, "zdjęcie", "zdjęcia", "zdjęć")
    ].filter(Boolean).join(" • ");
    badge.className = "status-badge";
    badge.textContent = state.selectedXmlIds.has(productKey) ? "Wybrany" : "Pominięty";
    body.append(content, badge, meta);

    if (product.product_url) {
      link.href = product.product_url;
      link.target = "_blank";
      link.rel = "noreferrer";
      link.textContent = "Produkt";
      link.className = "xml-product-link";
      body.appendChild(link);
    }

    row.append(checkbox, thumb, body);
    els.xmlProducts.appendChild(row);
  });
}

function getFilteredXmlProducts() {
  const query = normalizeSearch(els.xmlSearch.value);
  return state.xmlProducts.filter((product) => matchesXmlQuery(product, query));
}

function getCurrentXmlPageProducts() {
  const visibleProducts = getFilteredXmlProducts();
  const totalPages = Math.max(1, Math.ceil(visibleProducts.length / limits.xmlProductsPerPage));
  state.xmlPage = Math.min(Math.max(1, state.xmlPage), totalPages);
  const startIndex = (state.xmlPage - 1) * limits.xmlProductsPerPage;

  return visibleProducts.slice(startIndex, startIndex + limits.xmlProductsPerPage);
}

function updateXmlPagination(totalPages, visibleCount) {
  if (!els.xmlPagination) {
    return;
  }

  els.xmlPagination.hidden = visibleCount <= limits.xmlProductsPerPage;
  els.xmlPageInfo.textContent = `Strona ${state.xmlPage} z ${totalPages}`;
  els.xmlPrevPageBtn.disabled = state.xmlPage <= 1;
  els.xmlNextPageBtn.disabled = state.xmlPage >= totalPages;
}

function normalizeSearch(value) {
  return value.trim().toLocaleLowerCase("pl-PL");
}

function matchesXmlQuery(product, query) {
  if (!query) {
    return true;
  }

  return [
    product.item_id,
    product.source_item_id,
    product.name,
    product.brand,
    product.category,
    product.price
  ].filter(Boolean).some((value) => String(value).toLocaleLowerCase("pl-PL").includes(query));
}

function selectVisibleXmlProducts() {
  getCurrentXmlPageProducts().forEach((product) => state.selectedXmlIds.add(xmlProductKey(product)));

  renderXmlProducts();
  updateCounters();
}

function clearXmlSelection() {
  state.selectedXmlIds.clear();
  renderXmlProducts();
  updateCounters();
}

function changeXmlPage(delta) {
  const visibleProducts = getFilteredXmlProducts();
  const totalPages = Math.max(1, Math.ceil(visibleProducts.length / limits.xmlProductsPerPage));
  state.xmlPage = Math.min(Math.max(1, state.xmlPage + delta), totalPages);
  renderXmlProducts();
}

function xmlProductKey(product) {
  return String(product.xml_key || product.item_id || "");
}

els.sourceTabs.forEach((tab) => {
  tab.addEventListener("click", () => setSource(tab.dataset.source));
});

els.addProductBtn.addEventListener("click", createProduct);
els.resetBtn.addEventListener("click", resetApp);
els.previewXmlBtn.addEventListener("click", previewXmlFeed);
els.cancelJobBtn.addEventListener("click", cancelActiveJob);
els.refreshJobsBtn.addEventListener("click", refreshJobHistory);
els.historySearch.addEventListener("input", () => refreshJobHistory(true));
els.resultPreviewClose.addEventListener("click", hideResultPreview);
els.xmlSearch.addEventListener("input", () => {
  state.xmlPage = 1;
  renderXmlProducts();
});
els.selectVisibleXmlBtn.addEventListener("click", selectVisibleXmlProducts);
els.clearXmlSelectionBtn.addEventListener("click", clearXmlSelection);
if (els.xmlPrevPageBtn) {
  els.xmlPrevPageBtn.addEventListener("click", () => changeXmlPage(-1));
}
if (els.xmlNextPageBtn) {
  els.xmlNextPageBtn.addEventListener("click", () => changeXmlPage(1));
}
els.styleReferenceFile.addEventListener("change", updateCounters);
els.brandLogoFile.addEventListener("change", updateCounters);
els.noAdCopy.addEventListener("change", syncCopyMode);
els.variantCount.addEventListener("change", () => updateSummary());
els.resolution.addEventListener("change", () => updateSummary());
els.imageQuality.addEventListener("change", () => updateSummary());
els.placement.addEventListener("change", () => updateSummary());
[els.headline, els.subtitle, els.benefit, els.cta, els.offer].forEach((input) => {
  input.addEventListener("input", updateSummary);
});

els.form.addEventListener("submit", (event) => {
  event.preventDefault();
  const payload = collectPayload();
  const error = validatePayload(payload);

  if (error) {
    showStatus(error, "Błąd");
    return;
  }

  startJobFlow(payload);
});

createProduct();
syncCopyMode();
refreshJobHistory();

function getFileMeta(input) {
  const file = input.files[0] || null;
  if (!file) {
    return null;
  }

  return {
    name: file.name,
    size: file.size,
    type: file.type
  };
}

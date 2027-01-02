<dl class="facts mb-1" id="statsRow"></dl>
<p class="text-muted" id="statsNote"></p>
<div id="alertWrap"></div>
<div class="toolbar">
  <div class="grow" style="max-width: 360px;">
    <label class="form-label" for="slotSearch">Find a person</label>
    <input type="search" class="form-control" id="slotSearch" placeholder="Name or employee code" />
  </div>
  <div class="end">
    <div class="dropdown">
      <button type="button" class="btn btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-download me-1"></i>Download</button>
      <ul class="dropdown-menu dropdown-menu-end">
        <li><a class="dropdown-item" href="#" id="chartPdf">Duty chart (PDF)</a></li>
        <li><a class="dropdown-item" href="#" id="exportExcel">Duty chart (Excel)</a></li>
      </ul>
    </div>
    <button type="button" id="generateBtn" class="btn btn-outline-primary" disabled>Make duties</button>
    <button type="button" id="publishBtn" class="btn btn-outline-primary" disabled>Publish</button>
  </div>
</div>
<div class="card-surface p-3"><div id="slotsWrap"><div class="skeleton" style="height:380px"></div></div></div>

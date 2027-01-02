<div id="lockNotice"></div>
<div class="row g-3">
  <div class="col-12 col-xl-5"><div class="card-surface p-4 h-100" id="cycleRoomsWrap"><div class="skeleton" style="height:320px"></div></div></div>
  <div class="col-12 col-xl-7">
    <div class="card-surface p-4 h-100">
      <div id="autoSeatWrap"></div>
      <details class="more">
        <summary>I already have the seating in Excel</summary>
        <p class="text-muted">Download the sheet, fill in or correct the rooms, and upload it. It replaces the seating of the sessions in the file.</p>
        <div class="d-flex flex-wrap gap-2 mb-2">
          <a href="#" id="seatingTemplate" class="btn btn-outline-secondary"><i class="bi bi-download me-1"></i>Download seating sheet</a>
          <button type="button" id="seatingUploadBtn" class="btn btn-outline-primary"><i class="bi bi-cloud-upload me-1"></i>Upload seating sheet</button>
          <input type="file" id="seatingFile" accept=".xlsx" class="d-none" />
        </div>
        <div id="seatingResult"></div>
      </details>
    </div>
  </div>
  <div class="col-12"><div class="card-surface p-4" id="sessionSeatsWrap"></div></div>
</div>

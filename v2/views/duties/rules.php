<div id="lockNotice"></div>
<form class="card-surface p-4" id="settingsForm" novalidate style="max-width: 980px;">
  <section class="mb-4 pb-4 border-bottom">
    <h2 class="h6 fw-semibold mb-1">Teachers in each room</h2>
    
    <div class="row g-3">
      <div class="col-12 col-sm-6 col-lg-4">
        <label class="form-label" for="set_threshold">A large room has more than</label>
        <input type="number" min="1" max="1000" class="form-control" id="set_threshold" name="room_threshold" />
        <div class="form-text">students</div>
        <div class="invalid-text" data-error-for="room_threshold"></div>
      </div>
      <div class="col-12 col-sm-6 col-lg-4">
        <label class="form-label" for="set_small">Teachers in a normal room</label>
        <input type="number" min="1" max="10" class="form-control" id="set_small" name="per_room_small" />
        
        <div class="invalid-text" data-error-for="per_room_small"></div>
      </div>
      <div class="col-12 col-sm-6 col-lg-4">
        <label class="form-label" for="set_large">Teachers in a large room</label>
        <input type="number" min="1" max="10" class="form-control" id="set_large" name="per_room_large" />
        
        <div class="invalid-text" data-error-for="per_room_large"></div>
      </div>
    </div>
  </section>
  <section class="mb-4 pb-4 border-bottom">
    <h2 class="h6 fw-semibold mb-1">Most duties one person can get</h2>
    <p class="text-muted mb-2">For the whole exam. 0 means no limit. Other designations have no limit.</p>
    <div class="row g-3">
      <div class="col-12 col-sm-6 col-lg-4">
        <label class="form-label" for="set_cap_asst">Assistant Professor</label>
        <input type="number" min="0" max="100" class="form-control" id="set_cap_asst" name="max_duties_asst" />
        
        <div class="invalid-text" data-error-for="max_duties_asst"></div>
      </div>
      <div class="col-12 col-sm-6 col-lg-4">
        <label class="form-label" for="set_cap_assoc">Associate Professor</label>
        <input type="number" min="0" max="100" class="form-control" id="set_cap_assoc" name="max_duties_assoc" />
        
        <div class="invalid-text" data-error-for="max_duties_assoc"></div>
      </div>
      <div class="col-12 col-sm-6 col-lg-4">
        <label class="form-label" for="set_cap_prof">Professor</label>
        <input type="number" min="0" max="100" class="form-control" id="set_cap_prof" name="max_duties_prof" />
        
        <div class="invalid-text" data-error-for="max_duties_prof"></div>
      </div>
      <div class="col-12 col-sm-6 col-lg-4">
        <label class="form-label" for="set_day">In one day</label>
        <input type="number" min="1" max="10" class="form-control" id="set_day" name="max_per_day" />
        
        <div class="invalid-text" data-error-for="max_per_day"></div>
      </div>
      <div class="col-12 col-sm-6 col-lg-4">
        <label class="form-label" for="set_reserve_limit">Reserve duties in the whole exam</label>
        <input type="number" min="0" max="100" class="form-control" id="set_reserve_limit" name="max_reserve_per_person" />
        
        <div class="invalid-text" data-error-for="max_reserve_per_person"></div>
      </div>
      <div class="col-12"><div class="form-check">
        <input type="checkbox" class="form-check-input" id="set_auto_raise" name="auto_raise_caps" />
        <label class="form-check-label" for="set_auto_raise">If staff run out, raise these limits automatically</label>
        <div class="form-text mt-0">One duty at a time: Assistant Professors first, then Associate Professors, then Professors.</div>
      </div></div>
      <div class="col-12 text-muted" id="raisedCapsNote"></div>
    </div>
  </section>
  <section class="mb-4 pb-4 border-bottom">
    <h2 class="h6 fw-semibold mb-1">Who can be chosen</h2>
    
    <div class="row g-3">
      <div class="col-12"><div class="form-check">
        <input type="checkbox" class="form-check-input" id="set_own" name="exclude_own_department" />
        <label class="form-check-label" for="set_own">Keep staff away from sessions where their own department has a paper</label>
        
      </div></div>
      <div class="col-12"><div class="form-check">
        <input type="checkbox" class="form-check-input" id="set_reserve_desig" name="reserve_asst_assoc_only" />
        <label class="form-check-label" for="set_reserve_desig">No Professors as reserves</label>
        <div class="form-text mt-0">Reserves come only from Assistant and Associate Professors.</div>
      </div></div>
      <div class="col-12">
        <div class="d-flex justify-content-between align-items-baseline gap-2">
          <div class="fw-semibold">Only these departments <span class="text-muted fw-normal">(optional)</span></div>
          <button type="button" class="btn btn-link btn-sm p-0" id="rotDeptClear">Use all departments</button>
        </div>
        <div class="text-muted mb-2" id="rotDeptSummary"></div>
        <div class="border rounded p-3" id="rotDeptList" style="max-height: 240px; overflow-y: auto;"></div>
        <div class="invalid-text" data-error-for="rotation_departments"></div>
      </div>
    </div>
  </section>
  <section class="mb-4 pb-4 border-bottom">
    <h2 class="h6 fw-semibold mb-1">Re-appear exams</h2>
    
    <div class="row g-3">
      <div class="col-12 col-sm-6">
        <label class="form-label" for="set_reappear_centre">Centre where they are held</label>
        <input type="text" maxlength="60" class="form-control" id="set_reappear_centre" name="reappear_centre" placeholder="e.g. PMMMNMTT" />
        
        <div class="invalid-text" data-error-for="reappear_centre"></div>
      </div>
    </div>
  </section>
  <details class="mb-4">
    <summary class="fw-semibold">Sessions that have no seating yet</summary>
    <p class="text-muted mt-2 mb-2">Until rooms are allotted, the number of teachers is estimated from these values. With seating, reserves follow the rooms of a centre: 1 room none, 2&ndash;4 rooms 1, more than 4 rooms 2.</p>
    <div class="row g-3">
      <div class="col-12 col-sm-6 col-lg-4">
        <label class="form-label" for="set_spi">Students per teacher</label>
        <input type="number" min="1" max="1000" class="form-control" id="set_spi" name="students_per_invigilator" />
        
        <div class="invalid-text" data-error-for="students_per_invigilator"></div>
      </div>
      <div class="col-12 col-sm-6 col-lg-4">
        <label class="form-label" for="set_min">Fewest teachers in a session</label>
        <input type="number" min="0" max="500" class="form-control" id="set_min" name="min_per_slot" />
        
        <div class="invalid-text" data-error-for="min_per_slot"></div>
      </div>
      <div class="col-12 col-sm-6 col-lg-4">
        <label class="form-label" for="set_reserve">Reserves in a session</label>
        <input type="number" min="0" max="100" class="form-control" id="set_reserve" name="reserve_per_slot" />
        
        <div class="invalid-text" data-error-for="reserve_per_slot"></div>
      </div>
    </div>
  </details>
  <button type="submit" class="btn btn-primary" id="saveSettingsBtn">Save rules</button>
</form>

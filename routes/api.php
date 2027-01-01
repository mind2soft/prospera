<?php

// The public API's routes (issue #148). Phase A ships the stack only —
// no /api domain endpoints exist yet; Phase B registers them here.
//
// bootstrap/app.php loads this file behind the /api prefix and the api
// middleware stack (outermost first): request auditing (Phase B), version
// negotiation, bearer-key authentication, the api.access tier gate, then
// the per-key and per-user rate limits. The file is deliberately not
// loaded while wayfinder scans routes (its generator boots the app): the
// bearer-token surface has no place in the session frontend's route
// catalog.

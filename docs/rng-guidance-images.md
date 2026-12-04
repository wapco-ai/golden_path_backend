# RNG guidance-only images

`GET /api/v1/landmark-view-image` accepts `source=guidance_points`.
The query must include a smallint `floor`, WGS84 `geo[lat]` / `geo[lng]`, and `heading`.

A match returns `status=OK`, `source=guidance_points`, `guidance_point_id`, and `image`.
No match returns HTTP 200, `status=NO_MATCH`, `source=guidance_points`, `image=null`,
and `reason=NO_GUIDANCE_IMAGE_MATCH`. It never calls the POI fallback in this mode.
The default `source=auto` keeps the previous guidance-first / POI-fallback behavior.

## Two-stage guidance selection

Guidance point selection and guidance image selection are intentionally separate.

### 1. Select the guidance point

The backend first considers active points on the requested floor. A point must satisfy:

- the point belongs to the same mapped space as the observer. Configured public area groups share their member polygons. Stored point area IDs must agree with the polygon. Points without an area ID are located spatially. Overlaps prefer polygon interiors, then smaller polygons, then area ID
- clients may supply WGS84 `scope_geo[lat]` and `scope_geo[lng]` from confirmed route progress for area membership. Otherwise the observer position is used. Distance and bearing always use `geo`
- all eligible points are considered regardless of saved radius, request distance or candidate count
- the bearing from the user to the point must be inside the request FOV around `heading`

Candidate points are ranked by distance, then angular distance from the center of the
request FOV, then point `sort_order`.

If the best visible point has no images, it is skipped and the next visible point is tried.
The same happens when a point has image rows but none has usable direction metadata.

The shrine local-north offset is NOT used in this stage.

### 2. Select the image for that point

Compare the direction of travel with each photo's camera azimuth in shrine-local north:

`local_view_bearing = normalize(heading - local_north_offset)`

Use the photo's numeric azimuth or its compass orientation. Skip photos with no known
direction. A photo qualifies only when its circular angular difference is at most
half its own `fov_deg` (default 60 degrees). Choose the closest eligible angle, using
image sort order for ties. If no photo qualifies at the current point, try the next
visible point. The guidance-only endpoint returns `NO_MATCH` when none qualify.

Guidance image orientations/azimuths are authored against the shrine-wide local north.
The default offset remains `30` degrees clockwise. Stored image azimuths and the route
`heading` returned by the API are not rewritten.

The response includes diagnostics such as `bearing_to_guidance_deg`,
`point_angle_diff_deg`, `bearing_guidance_to_user_deg`, `local_view_bearing_deg`,
`image_angle_diff_deg`, and `imageMatched`.

This is an application-code-only update. No new migration, SQL, graph rebuild,
Composer dependency update or historical baseline change is required.

## Verification

`cd src && vendor/bin/phpunit tests/Feature --filter='Guidance(ImageSource|Coverage)Test'`

These contract tests mock database calls. The integration suite exercises candidate selection against PostGIS using temporary tables.
Spatial behavior still requires local acceptance testing with the real PostGIS dataset.

## Geometry policy

Guidance points are visual aids only. No routing geometry or steps are generated here.
`doors.geom` remains display-only; route and step geometries remain the responsibility
of `routing_edges_static` / `door_access_points`. No graph-generation code is changed.

## Rollback

Revert this application-code change through a PR. No database rollback is needed.

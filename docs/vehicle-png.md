# Approved vehicle cutouts

Keep a manifest and its RGBA PNGs together outside the public directory. Only use images cleared for commercial display and storage on our CDN. Retain the license contract privately. Use a public source page without access tokens. Check body type, market, facelift, year and attribution before setting approved to true. If multiple bodies share a model and year, leave ambiguous matches out. No automated visual or legal verification is performed.

Example input with illustrative codes and unapproved metadata

```json
[{
  "make":"toyota","model":"corolla","start":2022,"end":2022,
  "file":"corolla-eg-2022.png","approved":false,
  "source":"https://example.org/car","credit":"Provider name","license":"Agreement name"
}]
```

Use the local catalog codes. Supply explicit inclusive bounds inside the model year range. Resolve catalog errors before importing any affected rows. The default file limit is 5 MiB, with a minimum width of 320 px and maximum area of 10 MP. Supply flat filenames using letters, digits, hyphens or underscores. Preflight the entire batch before publishing.

```sh
php artisan automind:import-vehicle-png /private/batch/manifest.json
php artisan automind:import-vehicle-png /private/batch/manifest.json --apply
```

Apply writes public content-addressed objects to VEHICLE_IMAGE_DISK. Each row commits separately. Retry the same manifest after interruption. Overlapping approved ranges and changed images in the same range are refused. Existing catalog images remain as fallback. Check /api/v1/vehicle-catalog/makes/{make}/models?year={year} and the saved vehicle on both sides of the year boundaries. The client prefers the owner's personal photo when available.

On shared hosts that block /storage, pass --public-images during both preflight and import. This stores only verified cutouts in public/images/vehicle-models/reviewed. The manifest and original source files stay outside the web root.

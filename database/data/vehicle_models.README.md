# Vehicle model catalog

`vehicle_models.json` is AutoMind's offline make/model snapshot. It contains
5,904 model nameplates across every one of the 184 supported makes. Model names
remain editable through the admin catalog, and API clients must also offer an
**Other model** option because new and regional nameplates can appear between
snapshot updates.

The snapshot combines and deduplicates:

- [VehiclesDB](https://vehiclesdb.com), pinned at commit
  `03039f8bbf3f0e6081f5c7e883aa5e319199c5ea` (CC-BY 4.0).
- [vehicle-makes-models](https://github.com/gor3a/vehicle-makes-models),
  pinned at the commit recorded in `_meta` (model snapshot attribution recorded
  at import time; generation facts are ODbL 1.0).
- [global-car-models](https://github.com/serhatkildaci/global-car-models),
  pinned at commit `44da5c9e5e0f3162d65579033f7a641473308b11`
  (MIT).
- AutoMind's existing Egypt-focused catalog and a small supplement for marques
  absent from the upstream snapshots.

Required licenses, source notices, and the full VehiclesDB attribution are in
`vehicle_model_sources/`. Product surfaces using this data must include the
VehiclesDB credit described there in their About/Credits screen.

`vehicle_generations.json` adds distinct production eras and body shapes from
the pinned `vehicle-makes-models` snapshot. Every remaining catalog model gets
a generated `catalog-range` row during seeding so the API can always resolve a
model/year to either a model photo or its make logo. See
`vehicle_model_sources/VEHICLE_MAKES_MODELS_DATA_LICENSE.md` for ODbL terms.

`vehicle_model_additions.json` adds post-2000 nameplates the snapshot misses
(339 models, including 16 makes common in Egypt and other markets such as GAC,
Exeed, Kaiyi, Soueast and Bestune). They were collected from Wikidata (CC0)
and @meterapp/vehicle-db (CC BY 4.0, see
`vehicle_model_sources/METERAPP_VEHICLE_DB_ATTRIBUTION.md`), then reviewed by
hand to drop chassis codes, trims, concepts and duplicates. The seeder merges
them into the catalog and creates the new makes with text logos.

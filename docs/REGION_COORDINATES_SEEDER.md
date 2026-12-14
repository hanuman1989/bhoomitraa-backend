# Region Coordinates Seeder

The standalone seeder fills missing coordinate pairs and replaces pairs where both values are zero. It uses the English name and complete parent hierarchy for each country, state, district, or subdistrict. Both active and inactive regions are eligible. Once a coordinate pair is populated, reruns skip that region.

## Google Maps agreement and setup

Google's public policy restricts bulk downloading geocodes. Its published service terms describe limited caching and a separate exception for certain isolated, end-user uses. A shared region catalogue requires applicable rights for both the bulk lookup and permanent storage. Review the agreement that applies to your billing account before running the import. [Google Geocoding policies](https://developers.google.com/maps/documentation/geocoding/policies) · [Google Maps Service Specific Terms](https://cloud.google.com/maps-platform/terms/maps-service-terms)

If your agreement explicitly permits this workflow, enable the Geocoding API in a billing-enabled project. Configure a server-side API key restricted to Geocoding and the server's egress IP. Keep it out of frontend configuration and redact the query key in outbound HTTP instrumentation. [Google Geocoding API key setup](https://developers.google.com/maps/documentation/geocoding/guides-v3/get-api-key)

```dotenv
GOOGLE_MAPS_GEOCODING_API_KEY="your_server_side_key"
```

Run the command interactively to confirm coverage. If there are eligible records, the command fails closed with `--no-interaction`, including when Laravel's `--force` option is used.

```bash
php artisan db:seed --class=RegionCoordinatesSeeder
```

The command prints per-region outcomes and a summary. Credential, billing, or persistent quota failures stop the run. Individual misses and mismatches continue to the next region. The command updates latitude, longitude, and `updated_at` together after an exact administrative match.

## Permanent coordinates from another source

If your Google agreement lacks the required rights, use an independently licensed dataset. GeoNames publishes India gazetteer data under CC BY 4.0. Review the administrative type and full hierarchy against the LGD catalogue, retain the source release and original identifiers, and give attribution where the data is used. Load the reviewed coordinates through a separate offline import. [GeoNames data and license](https://download.geonames.org/export/dump/readme.txt)

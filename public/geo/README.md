# Map boundaries

Built with `php bin/console geo:build ADM1.geojson ADM2.geojson ADM3.geojson` from the
geoBoundaries simplified files for Kenya (gbOpen, release 6). Each feature carries the IEBC
code (`code`) of the area it was matched to, so the map joins to the voter figures by code.

Administrative boundaries courtesy of geoBoundaries.org (Runfola et al., 2020):
- Counties (ADM1): Regional Centre for Mapping of Resources for Development (RCMRD), public domain.
- Constituencies (ADM2): IEBC / UN OCHA, CC BY 3.0 IGO.
- Wards (ADM3): Kenya County Assembly Boundaries (benaboki), CC BY 4.0.

Boundaries are for display only. The constituency and ward files come from different sources
and do not line up exactly everywhere. Matching notes from the last build:
- 47/47 counties, 290/290 constituencies, 1,446/1,450 wards matched.
- No shape found for wards 0097 Hirimani, 0118 Wumingu/Kishushe, 0216 Sala and 0239 Logo Logo.
  They are listed and searchable but not drawn.
- Diaspora, Prisons and the diaspora "wards" (countries) have no shapes by design.

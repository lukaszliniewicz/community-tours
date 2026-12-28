import React from 'react';
import { CheckField, SelectField, inputClass } from './fields';

const MAP_STYLES = {
    'Free of charge': {
        'https://tile.openstreetmap.org/{z}/{x}/{y}.png': 'OpenStreetMap',
        'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}': 'Satellite pictures (Esri)'
    },
    'Google Maps': {
        'google:roadmap': 'Google, roads',
        'google:satellite': 'Google, satellite pictures',
        'google:hybrid': 'Google, satellite pictures with names',
        'google:terrain': 'Google, hills and valleys'
    },
    'Stadia Maps': {
        'https://tiles.stadiamaps.com/styles/stamen_watercolor.json': 'Stadia, watercolour',
        'https://tiles.stadiamaps.com/styles/alidade_smooth.json': 'Stadia, pale',
        'https://tiles.stadiamaps.com/styles/outdoors.json': 'Stadia, outdoors'
    }
};
// Named as in the menu of the map.
const OTHER_MAPS = {
    osm: 'OpenStreetMap',
    esri_satellite: 'Esri Satellite',
    google_roadmap: 'Google Roadmap',
    google_satellite: 'Google Satellite',
    google_hybrid: 'Google Hybrid',
    google_terrain: 'Google Terrain'
};

const PROVIDER_EXAMPLE = `{
  "version": 1,
  "defaultProviderId": "self_hosted",
  "providers": [{
    "id": "self_hosted",
    "label": "Self-hosted vector map",
    "renderer": "maplibre",
    "source": {
      "kind": "style",
      "styleUrl": "/maps/styles/tour/style.json"
    },
    "cachePolicy": "self-hosted-warmable",
    "attribution": []
  }]
}`;

export default function MapSettings({ draftSettings, setDraftSettings, toggleCsvSetting }) {
    const set = (key) => (value) => setDraftSettings(previous => ({ ...previous, [key]: value }));
    const otherMaps = draftSettings.available_map_layers.split(',');

    return (
        <div className="space-y-6">
            <SelectField
                label="Map style"
                hint="Google and Stadia maps need a key that the administrator of the site enters. If the map of the tour stays empty, choose OpenStreetMap."
                value={draftSettings.map_tile_url}
                onChange={set('map_tile_url')}
            >
                {!Object.values(MAP_STYLES).some(styles => draftSettings.map_tile_url in styles) && (
                    <option value={draftSettings.map_tile_url}>Another map: {draftSettings.map_tile_url}</option>
                )}
                {Object.entries(MAP_STYLES).map(([group, styles]) => (
                    <optgroup key={group} label={group}>
                        {Object.entries(styles).map(([url, name]) => <option key={url} value={url}>{name}</option>)}
                    </optgroup>
                ))}
            </SelectField>
            <fieldset>
                <legend className="text-sm font-bold text-slate-700">Other map styles people can switch to</legend>
                <div className="grid sm:grid-cols-2">
                    {Object.entries(OTHER_MAPS).map(([id, name]) => (
                        <CheckField key={id} label={name} checked={otherMaps.includes(id)} onChange={checked => toggleCsvSetting('available_map_layers', id, checked)} />
                    ))}
                </div>
            </fieldset>
            <SelectField label="Shape of the pins" value={draftSettings.pin_style} onChange={set('pin_style')}>
                <option value="circle">Circle</option>
                <option value="teardrop">Drop</option>
                <option value="square">Square</option>
            </SelectField>
            <div>
                <CheckField label="Join the stops with lines" checked={draftSettings.show_connecting_lines} onChange={set('show_connecting_lines')} />
                <CheckField label="Show stops close to each other as one pin" checked={draftSettings.group_proximate_stops} onChange={set('group_proximate_stops')} />
                <CheckField label="Hide the names of places (Google maps only)" checked={draftSettings.map_hide_labels} onChange={set('map_hide_labels')} />
            </div>
            <details>
                <summary className="flex min-h-11 cursor-pointer items-center text-sm text-slate-700 underline">Your own map source, for technical people</summary>
                <div className="space-y-2">
                    <p id="ct-map-source-hint" className="text-sm leading-6 text-slate-600">
                        A version 1 provider document in JSON. It replaces the map style above and can name Google maps, MapLibre styles, XYZ or TMS raster tiles and PMTiles. Addresses start with https:// or, on this site, with a slash. Do not put API keys here. It is checked when you publish.
                    </p>
                    <textarea
                        rows={12}
                        spellCheck={false}
                        aria-label="Map source as JSON"
                        aria-describedby="ct-map-source-hint"
                        className={`${inputClass} font-mono`}
                        value={draftSettings.map_provider_config}
                        onChange={event => set('map_provider_config')(event.target.value)}
                        placeholder={PROVIDER_EXAMPLE}
                    />
                </div>
            </details>
        </div>
    );
}

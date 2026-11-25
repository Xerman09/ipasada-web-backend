import './bootstrap';

import Alpine from 'alpinejs';
import collapse from '@alpinejs/collapse';
import L from 'leaflet';

import { createEcho } from './echo';
import { registerMapComponents } from './components/maps';
import { registerLiveComponents } from './components/live';

window.L = L;
window.Echo = createEcho();

Alpine.plugin(collapse);
registerMapComponents(Alpine);
registerLiveComponents(Alpine);

window.Alpine = Alpine;
Alpine.start();

import { createApp } from 'vue';
import { createPinia } from 'pinia';
import 'uno.css';
import { router } from './router';
import './platform/platform.css';
import App from './App.vue';

createApp(App).use(createPinia()).use(router).mount('#app');

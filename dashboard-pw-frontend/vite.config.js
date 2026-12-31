import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import path from 'path'

// https://vite.dev/config/
export default defineConfig({
  plugins: [vue()],
  define: {
    'APP_VERSION': JSON.stringify(process.env.npm_package_version),
  },
  resolve: {
    alias: {
      '@': path.resolve(__dirname, './src'),
    },
  },
  server: {
    proxy: {
      '/api': {
        target: 'http://localhost:8000',
        changeOrigin: true,
      },
    },
  },
  build: {
    rollupOptions: {
      output: {
        manualChunks: {
          'vendor-vue': ['vue', 'vue-router', 'pinia', 'axios'],
          'vendor-vuetify': ['vuetify'],
          'vendor-echarts': ['echarts', 'vue-echarts'],
          'vendor-apexcharts': ['apexcharts', 'vue3-apexcharts'],
          'vendor-chartjs': ['chart.js'],
          'vendor-xlsx': ['xlsx'],
        },
      },
    },
  },
})

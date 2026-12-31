import { defineStore } from 'pinia'
import { ref, computed } from 'vue'

const readUser = () => {
  try {
    const raw = localStorage.getItem('user')
    return raw && raw !== 'null' ? JSON.parse(raw) : {}
  } catch {
    return {}
  }
}

export const useAuthStore = defineStore('auth', () => {
  const user = ref(readUser())
  const isSuperAdmin = computed(() => user.value?.role === 'superadmin')

  function sync() {
    user.value = readUser()
  }

  function setUser(nextUser) {
    user.value = nextUser || {}
    localStorage.setItem('user', JSON.stringify(user.value))
  }

  function clear() {
    user.value = {}
    localStorage.removeItem('token')
    localStorage.removeItem('user')
  }

  return { user, isSuperAdmin, sync, setUser, clear }
})

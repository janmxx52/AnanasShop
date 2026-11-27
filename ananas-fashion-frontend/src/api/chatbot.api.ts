import { http } from '@/lib/http'
import type { ProductLite } from '@/types/product'

export type ChatbotMessage = {
  role: 'user' | 'assistant'
  content: string
  products?: ProductLite[]
}

type ChatbotResponse = {
  success: boolean
  data: {
    message: string
    products: ProductLite[]
  }
}

export const chatbotApi = {
  async send(message: string, history: Array<Pick<ChatbotMessage, 'role' | 'content'>>) {
    const response = await http.post<ChatbotResponse>('/chatbot/message', { message, history })
    return response.data.data
  },
}

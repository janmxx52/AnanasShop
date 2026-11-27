import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import '@testing-library/jest-dom/vitest'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { MemoryRouter } from 'react-router-dom'
import { chatbotApi } from '@/api/chatbot.api'
import { ChatbotWidget } from '@/components/chatbot/ChatbotWidget'

vi.mock('@/api/chatbot.api', () => ({
  chatbotApi: { send: vi.fn() },
}))

const product = {
  id: 42,
  name: 'Basas Classic - White',
  slug: 'basas-classic-white',
  description: null,
  base_price: 650000,
  sale_price: null,
  is_active: true,
  rating_avg: null,
  review_count: 0,
  category: { id: 1, name: 'Giày', slug: 'giay' },
  brand: { id: 1, name: 'Ananas', slug: 'ananas' },
  variants: [],
  images: [{ id: 1, url: '/shoe.jpg', is_primary: true }],
}

describe('ChatbotWidget', () => {
  beforeEach(() => vi.clearAllMocks())

  it('opens, sends a prompt, and renders real product results', async () => {
    vi.mocked(chatbotApi.send).mockResolvedValue({
      message: 'Mẫu này phù hợp với ngân sách của bạn.',
      products: [product],
    })
    const user = userEvent.setup()
    render(<MemoryRouter><ChatbotWidget /></MemoryRouter>)

    await user.click(screen.getByRole('button', { name: 'Mở trợ lý mua sắm' }))
    await user.click(screen.getByRole('button', { name: 'Tìm sản phẩm dưới 1 triệu' }))

    expect(await screen.findByText('Mẫu này phù hợp với ngân sách của bạn.')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: /Basas Classic - White/ })).toHaveAttribute('href', '/products/basas-classic-white')
    expect(chatbotApi.send).toHaveBeenCalledWith('Tìm sản phẩm dưới 1 triệu', [])
  })

  it('shows a retryable error when the API fails and prevents duplicate sends while loading', async () => {
    let resolveRequest: ((value: { message: string; products: typeof product[] }) => void) | undefined
    vi.mocked(chatbotApi.send).mockImplementation(() => new Promise((resolve) => { resolveRequest = resolve }))
    const user = userEvent.setup()
    render(<MemoryRouter><ChatbotWidget /></MemoryRouter>)

    await user.click(screen.getByRole('button', { name: 'Mở trợ lý mua sắm' }))
    await user.type(screen.getByLabelText('Tin nhắn'), 'Tìm giày')
    await user.click(screen.getByRole('button', { name: 'Gửi' }))
    expect(screen.getByText('Đang tìm thông tin…')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Gửi' })).toBeDisabled()
    resolveRequest?.({ message: 'Đây là gợi ý.', products: [] })
    await waitFor(() => expect(screen.queryByText('Đang tìm thông tin…')).not.toBeInTheDocument())

    vi.mocked(chatbotApi.send).mockRejectedValueOnce(new Error('network'))
    await user.type(screen.getByLabelText('Tin nhắn'), 'Tìm áo')
    fireEvent.submit(screen.getByLabelText('Tin nhắn').closest('form')!)
    expect(await screen.findByRole('alert')).toHaveTextContent('Chưa gửi được tin nhắn. Bạn thử lại nhé.')
  })
})

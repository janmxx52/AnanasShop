import { useEffect, useRef, useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import { chatbotApi, type ChatbotMessage } from '@/api/chatbot.api'
import { PriceText } from '@/components/ui/PriceText'
import { getProductListCardPrice } from '@/lib/pricing'
import { resolveProductCardImages } from '@/lib/product-images'
import type { ProductLite } from '@/types/product'

const suggestedPrompts = [
  'Tìm sản phẩm dưới 1 triệu',
  'Gợi ý giày đi học',
  'Tìm sản phẩm đang giảm giá',
]

const greeting: ChatbotMessage = {
  role: 'assistant',
  content: 'Xin chào! Mình có thể giúp bạn tìm sản phẩm hoặc giải đáp thông tin mua hàng.',
}

function ProductRecommendation({ product }: { product: ProductLite }) {
  const image = resolveProductCardImages(product).mainImage
  const sale = product.sale_price !== null && product.sale_price < product.base_price
  const currentPrice = getProductListCardPrice(product)

  return (
    <Link
      to={`/products/${product.slug}`}
      className="flex gap-3 rounded border border-neutral-200 bg-white p-2 transition hover:border-[#f15a24]"
    >
      <img src={image} alt={product.name} className="h-16 w-16 shrink-0 rounded object-cover" loading="lazy" />
      <span className="min-w-0 flex-1">
        <span className="line-clamp-2 block text-xs font-semibold text-neutral-900">{product.name}</span>
        <span className="mt-1 block text-sm font-bold text-neutral-900">
          <PriceText value={currentPrice} />
        </span>
        {sale ? <span className="text-[11px] text-neutral-400 line-through"><PriceText value={currentPrice + product.base_price - product.sale_price!} /></span> : null}
        <span className="mt-0.5 block text-[11px] font-medium text-[#f15a24]">Xem sản phẩm →</span>
      </span>
    </Link>
  )
}

export function ChatbotWidget() {
  const [open, setOpen] = useState(false)
  const [messages, setMessages] = useState<ChatbotMessage[]>([greeting])
  const [input, setInput] = useState('')
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')
  const scrollArea = useRef<HTMLDivElement>(null)

  useEffect(() => {
    scrollArea.current?.scrollTo?.({ top: scrollArea.current.scrollHeight, behavior: 'smooth' })
  }, [messages, loading, open])

  const sendMessage = async (text: string) => {
    const content = text.trim()
    if (!content || loading) return

    const userMessage: ChatbotMessage = { role: 'user', content }
    const nextMessages = [...messages, userMessage]
    setMessages(nextMessages)
    setInput('')
    setError('')
    setLoading(true)

    try {
      const history = nextMessages.slice(1, -1).slice(-8).map((item) => ({
        role: item.role,
        content: item.role === 'assistant' && item.products?.length
          ? `${item.content}\nSản phẩm đã giới thiệu: ${item.products.map((product) => `${product.name} (slug: ${product.slug})`).join('; ')}`
          : item.content,
      }))
      const result = await chatbotApi.send(content, history)
      setMessages([...nextMessages, { role: 'assistant', content: result.message, products: result.products }])
    } catch {
      setError('Chưa gửi được tin nhắn. Bạn thử lại nhé.')
    } finally {
      setLoading(false)
    }
  }

  const handleSubmit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    void sendMessage(input)
  }

  return (
    <>
      {open ? (
        <section
          aria-label="Trợ lý mua sắm Ananas"
          className="fixed inset-x-3 bottom-20 z-50 flex h-[min(620px,calc(100dvh-7rem))] flex-col overflow-hidden rounded-lg border border-neutral-200 bg-white shadow-2xl sm:inset-auto sm:bottom-24 sm:right-6 sm:w-[380px]"
        >
          <header className="flex items-center justify-between bg-[#222] px-4 py-3 text-white">
            <div>
              <h2 className="text-sm font-bold">Trợ lý Ananas</h2>
              <p className="text-[11px] text-neutral-300">Tìm sản phẩm và hỗ trợ mua hàng</p>
            </div>
            <div className="flex items-center gap-2">
              <button
                type="button"
                onClick={() => { setMessages([greeting]); setError('') }}
                disabled={loading}
                className="rounded px-2 py-1 text-xs text-neutral-200 hover:bg-white/10 disabled:opacity-50"
                aria-label="Xóa hội thoại"
              >
                Xóa
              </button>
              <button type="button" onClick={() => setOpen(false)} className="h-8 w-8 rounded text-lg hover:bg-white/10" aria-label="Đóng chat">×</button>
            </div>
          </header>

          <div ref={scrollArea} className="flex-1 space-y-3 overflow-y-auto bg-[#f8f8f8] p-3" aria-live="polite">
            {messages.map((item, index) => (
              <div key={`${item.role}-${index}`} className={`flex ${item.role === 'user' ? 'justify-end' : 'justify-start'}`}>
                <div className={`max-w-[88%] space-y-2 ${item.role === 'user' ? 'rounded-lg rounded-br-sm bg-[#222] px-3 py-2 text-white' : 'w-full'}`}>
                  <p className={`whitespace-pre-wrap text-sm leading-5 ${item.role === 'assistant' ? 'rounded-lg rounded-bl-sm border border-neutral-200 bg-white px-3 py-2 text-neutral-800' : ''}`}>
                    {item.content}
                  </p>
                  {item.products?.length ? (
                    <div className="space-y-2">
                      {item.products.map((product) => <ProductRecommendation key={product.id} product={product} />)}
                    </div>
                  ) : null}
                </div>
              </div>
            ))}
            {loading ? <p className="w-fit animate-pulse rounded-lg border border-neutral-200 bg-white px-3 py-2 text-sm text-neutral-500">Đang tìm thông tin…</p> : null}
            {error ? <p role="alert" className="text-xs text-red-700">{error}</p> : null}
            {messages.length === 1 ? (
              <div className="flex flex-wrap gap-2 pt-1">
                {suggestedPrompts.map((prompt) => (
                  <button key={prompt} type="button" onClick={() => void sendMessage(prompt)} className="rounded-full border border-neutral-300 bg-white px-3 py-1.5 text-xs text-neutral-700 hover:border-[#f15a24] hover:text-[#f15a24]">
                    {prompt}
                  </button>
                ))}
              </div>
            ) : null}
          </div>

          <form onSubmit={handleSubmit} className="flex items-center gap-2 border-t border-neutral-200 bg-white p-3">
            <label className="sr-only" htmlFor="chatbot-message">Tin nhắn</label>
            <input
              id="chatbot-message"
              value={input}
              onChange={(event) => setInput(event.target.value)}
              placeholder="Bạn đang tìm gì?"
              maxLength={1200}
              disabled={loading}
              className="min-w-0 flex-1 rounded border border-neutral-300 px-3 py-2 text-sm outline-none focus:border-[#f15a24]"
            />
            <button type="submit" disabled={loading || !input.trim()} className="rounded bg-[#f15a24] px-3 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50">
              Gửi
            </button>
          </form>
        </section>
      ) : null}

      <button
        type="button"
        onClick={() => setOpen((value) => !value)}
        aria-label={open ? 'Đóng trợ lý mua sắm' : 'Mở trợ lý mua sắm'}
        aria-expanded={open}
        className="fixed bottom-4 right-4 z-50 flex h-14 items-center gap-2 rounded-full bg-[#f15a24] px-5 text-sm font-bold text-white shadow-lg transition hover:bg-[#dc4b18] focus:outline-none focus:ring-2 focus:ring-[#f15a24] focus:ring-offset-2"
      >
        <span aria-hidden="true">✦</span> Hỏi Ananas
      </button>
    </>
  )
}

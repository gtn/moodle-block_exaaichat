### v5.2 (2026120601) ###
* Fixed Azure AI and other Moodle AI providers breaking the page with the chat (Moodle 4.5) or not working in the chat (Moodle 5.x)

### v5.2 (2026110200) ###
* gpt-5.1 and newer (e.g. gpt-5.6-luna) can now be used with tool calling in the Chat API (reasoning is turned off automatically there)
* New site-wide and block setting to turn off tool calling (the AI retrieving Moodle data like courses, participants and grades)
* "Maximum output tokens" can now also be set per block for the Responses API
* Fixed the popped-out chat being cut off by the block drawer in Safari

### v5.2 (2026091000) ###
* Moodle 5.2 compatibility
* Renamed the maximum length setting to maximum output tokens, increased its default to 1500, and applied it consistently across completion APIs

### v5.1 (2026080600) ###
* Azure now supports tool calling (function calling), so the AI can also use grade and course placeholders when using Azure
* compatible with gpt-5.6 (including the sol, terra and luna variants)

### v5.1 (2026061900) ###
* exabisAI now supports RAG (Retrieval-Augmented Generation): upload your own documents and let the AI answer questions directly from your course material
* Teachers can configure multiple AI providers per course (e.g. OpenAI + Ollama), each with its own api type, api key, model, endpoint and instruction; students pick the provider in the chat dialog
* Each additional provider can have its own instruction (falls back to the block instruction when empty)
* Reorganized the block settings form

### v5.1 (2026030300) ###
* compatible with gpt-5.2

### v5.1 (2026022000) ###
* terms of service logic

### v5.1 (2026021900) ###
* fix UI for arabic language with rtl text direction
* fix block on dashboard

### v3.2 (2025121600) ###
* New setting: allow AI Placement on frontpage
- Rename Setting: allow guests

### v3.2 (2025121000) ###
* More detailed error message when curlsecurityblockedhosts or curlsecurityallowedhosts block the request
* add more info to the debug log to troubleshoot issues

### v3.2 (2025120700) ###
* Check if url was blocked by curlsecurityblockedhosts setting
* Better error handling in javascript
* localhost endpoints don't require api key

### v3.2 (2025120300) ###
* Fixes for ollama on localhost

### v3.2 (2025120200) ###
* Fixes for ollama in Moodle AI Providers and on localhost
* Fix some moodle41 issues
* Reports are on by default
* Fix incorrect default setting

### v3.2 (2025112800) ###
* Integration of Ollama and Gemini AI providers
* Source of truth placeholders are also available in the admin settings
* Admin Settings now allows to define a different model.
* Update OpenAI Models list

### v3.2 (2025112700) ###
* Improve ai placement integration
* fix block edit url

### v3.2 (2025112500) ###
* Improve error handling
* Fix: default apikey only allowed when using default endpoint

### v3.2 (2025112100) ###
* New Block Setting: Retention Period (days)
  How long (in days) to keep the logs. After this period, logs will be automatically deleted.
* Moodle AI Provider integration
* Users can now select different AI providers in the chat dialog
* Chat history is now saved in the Browser (localstorage), so after page reload the chat history is still available
* Modernize chat styling and input styling

### v3.1 (2025111200) ###
* Allow inserting grades and grade ranges in the sourceoftruth field
* Allow configuring different Endpoints in Moodle Admin Settings and Block Instance Settings
  This allows using different AI providers (with openai compatible APIs) for different courses
* Allow configuring different AI models in Moodle Admin Settings and Block Instance Settings
  This allows using different models for different courses
* Improve the Placeholder selector UI (placeholders are now grouped by category and grade categories)
* Improve error handling when communicating with the AI provider and show more detailed error messages to the user
* Add german translation

### v3.0.1 (2025060400) ###
* initial public release of exaaichat block

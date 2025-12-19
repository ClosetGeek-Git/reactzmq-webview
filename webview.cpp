#include "rapidjson/document.h"   
#include "rapidjson/prettywriter.h"


#include <thread>
#include <mutex> 
#include <condition_variable>
#include "webview_ext.h"
#include <winuser.h>
#include <string.h>

extern "C" {
	#include "zhelpers.h"
	#ifdef HAVE_CONFIG_H
	# include "config.h" 
	#endif 

	#include "php.h" 
	#include "ext/standard/info.h"
	#include "php_webview.h"
	#include "webview_arginfo.h"

	#include <main/php.h> 
	#include <main/SAPI.h> 
	#include <main/php_main.h>
	#include <main/php_variables.h>
	#include <main/php_ini.h> 
	#include <zend_ini.h>
	#include <zend_exceptions.h>

	#include <main/php_network.h>
}
 
#include <windows.h>  
#include <winsock2.h> 
#include <afunix.h>  

void DebugPrintfOutput(const char* szFormat, ...)
{
    char szBuff[1024];
    va_list arg;
    va_start(arg, szFormat);
    _vsnprintf(szBuff, sizeof(szBuff), szFormat, arg);
    va_end(arg);

    OutputDebugString(szBuff);
}

#define UNUSED(x) (void)x

static zend_class_entry *webview_class;
static zend_object_handlers webview_object_handlers;

bool do_fullscreen = false;

std::map<zend_long, std::string> vdj_config;

std::mutex mtx;
std::condition_variable cv;

typedef struct _webview_handle webview_handle;

struct _webview_handle {
	webview_t *w = NULL;
	int err= 0; 
    void *z_ctx; 
	void *zmq_jsevent;
	char *title;
	char *html;
	char *vdjconf = NULL;
	zend_long obj_id;
	HANDLE hphp_wv_thread;
	HWND *hWnd;
	int decknum;
	zend_object std;
};
 
typedef struct _php_zmq_context { 
	void *z_ctx;
	int io_threads;
	zend_bool is_persistent;
	zend_bool use_shared_ctx;     
	zend_long socket_count;
	int pid;
} php_zmq_context; 

typedef struct _php_zmq_context_object  { 
	php_zmq_context *context; 
	zend_object zo; 
} php_zmq_context_object;  

extern "C" {
	php_zmq_context_object *webview_context_from_obj(zend_object *obj)
	{
		return (php_zmq_context_object *)((char *)obj - XtOffsetOf(php_zmq_context_object, zo));
	}
}

static inline webview_handle *webview_from_obj(zend_object *obj)
{
	return (webview_handle *)((char *)(obj) - XtOffsetOf(webview_handle, std));
}

static zend_object *webview_create_object(zend_class_entry *class_type)
{
	webview_handle *intern = (webview_handle *)zend_object_alloc(sizeof(webview_handle), class_type);

	zend_object_std_init(&intern->std, class_type);
	object_properties_init(&intern->std, class_type);
	intern->std.handlers = &webview_object_handlers;

	return &intern->std;
}

static void webview_free_obj(zend_object* obj)
{
	webview_handle* webview_php_obj = webview_from_obj(obj);

	f_write("object freed!\n");
	
	zend_object_std_dtor(&webview_php_obj->std);
}

static void webview_destroy_object(zend_object *object) 
{
	webview_handle* webview_php_obj = webview_from_obj(object);
	
	if(webview_php_obj->obj_id != NULL)
	{
		vdj_config.erase(webview_php_obj->obj_id);
	}

	if(webview_php_obj->w != NULL)
	{
		webview_destroy_window(*webview_php_obj->w);
	}

	zend_objects_destroy_object(object);
	f_write("object destroyed!\n");
}

void wv_send(const char *seq, const char *req, void *arg)
{
	webview_handle *context = (webview_handle*)arg;
	
	std::string req_json = std::string(req);
	rapidjson::Document document;

	if(document.Parse(req).HasParseError())
	{
		DebugPrintfOutput("Webview:wv_send (internal): JSON parse error\n");
	
	}else
	{ 
		if(!document[0].HasMember("wvobjid"))
		{
			rapidjson::Value key("wvobjid", document.GetAllocator());
			rapidjson::Value val(context->obj_id);

			document[0].AddMember(key, val, document.GetAllocator());

			rapidjson::StringBuffer sb;
			rapidjson::PrettyWriter<rapidjson::StringBuffer> writer(sb);
			document.Accept(writer);

			req_json = sb.GetString();

		}
	}

	zmq_send (context->zmq_jsevent, req_json.c_str(), req_json.length(), 0);

	webview_return(context->w, seq, 0, "(()=>{})()");
}

static void cb_js_eval(webview_t w, void *arg)
{
	char* js = (char*)arg;
	webview_eval(w, js);
	
	free(js);
}

static void cb_webview_post_web_message_as_string(webview_t w, void *arg)
{
	char* msg = (char*)arg;
	webview_postWebMessageAsString(w, msg);
	free(msg);
}


void wv_set_conf(const char *seq, const char *req, void *arg)
{
	UNUSED(req);
	webview_handle *context = (webview_handle*)arg;

	if(vdj_config.find(context->obj_id) != vdj_config.end())
	{
		char* js = new char[vdj_config[context->obj_id].size() + 1];
		strcpy(js, vdj_config[context->obj_id].c_str());
		
		webview_dispatch(*context->w, cb_js_eval, (void *)js);
		
		DebugPrintfOutput("IN CALLBACK (obj_id): %ld\n", context->obj_id);
	}

	webview_return(context->w, seq, 0, "(()=>{})()");
}

void wv_close(const char *seq, const char *req, void *arg)
{
	UNUSED(req);
	webview_handle *context = (webview_handle*)arg;
	webview_terminate(context->w);
}

void wv_loaded(const char *seq, const char *req, void *arg)
{
	webview_handle *context = (webview_handle*)arg;


	static char zmq_req[ 300 ];
	sprintf( zmq_req, "{\"type\":\"js_loaded\", \"wv_obj_id\": %lu}", context->obj_id );

	zmq_send (context->zmq_jsevent, zmq_req, strlen(zmq_req), 0);
 
	webview_return(context->w, seq, 0, "(()=>{alert('FFFF');})()");
}

void wv_fullscreen(const char *seq, const char *req, void *arg)
{
	
	webview_handle *context = (webview_handle*)arg;
 
	if(strstr("[true]", req))
	{
		do_fullscreen = true;

	}else if(strstr("[false]", req))
	{
		do_fullscreen = false;
	
	}else if(do_fullscreen == true)
	{
		do_fullscreen = false;
	
	}else
	{
		do_fullscreen = true;
	}

	webview_fullscreen(*context->w, do_fullscreen);

	OutputDebugString("IN FULL_SCREEN");
	OutputDebugString(req);

	webview_return(context->w, seq, 0, "(()=>{})()");
}


ZEND_BEGIN_ARG_INFO_EX(arginfo_webview___construct, 0, 0, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(webview, __construct)
{
	webview_handle* webview_php_obj = (webview_handle*)webview_from_obj(Z_OBJ_P(getThis()));

	zval *data;
	
	if ((data = zend_hash_str_find(&EG(symbol_table), "_DECKNUMBER", sizeof("_DECKNUMBER")-1)) == NULL || Z_TYPE_P(data) != IS_LONG) {
		zend_throw_exception_ex(NULL, 0, "Native Webview:__construct() failed to find '$_DECKNUMBER' global variable\n");
		RETURN_THROWS();
	}
	
	webview_php_obj->decknum = (int)Z_LVAL_P(data);

	webview_php_obj->obj_id = (zend_long)webview_php_obj->std.handle;
}

DWORD WINAPI WebviewThread(PVOID lpParam)
{ 
	webview_handle* context = (webview_handle *)lpParam;	

	context->zmq_jsevent = zmq_socket (context->z_ctx, ZMQ_PUSH);
	if(context->zmq_jsevent == NULL)
	{
		context->err = 1;
		cv.notify_all(); 
		return 0;		
	}	

	std::string wv_event_addy = "inproc:///tmp/event/webview/" + std::to_string(context->decknum);

	int zc_rc = zmq_connect(context->zmq_jsevent, wv_event_addy.c_str());
	if(zc_rc < 0)
	{
		context->err = 2;
		cv.notify_all(); 
		return 0;
	}

	webview_t w = webview_create(1, NULL); 
	if(w == NULL)
	{
		context->err = 3;
		cv.notify_all(); 
		return 0;
	}
	
	context->w = &w;

	webview_bind(*context->w, "wv_loaded", wv_loaded, context);
	webview_bind(*context->w, "wv_send", wv_send, context);
	webview_bind(*context->w, "wv_close", wv_close, context);
	webview_bind(*context->w, "wv_fullscreen", wv_fullscreen, context);
	webview_bind(*context->w, "wv_set_conf", wv_set_conf, context);

	if(context->vdjconf != NULL)
	{
		vdj_config[context->obj_id] = "window.vdjconf = ";
		vdj_config[context->obj_id] += (char*)context->vdjconf;
		vdj_config[context->obj_id] += ";";
	}

	if(context->title != NULL)
	{
		webview_set_title(*context->w, context->title);
	}

	webview_navigate(*context->w, context->html);

	cv.notify_all(); 
	
	webview_run(*context->w);
	webview_terminate(context->w);

	return 0;
} 

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_webview_OpenWindow, 0, 2, _IS_BOOL, 0)
	ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, zuser_html, IS_STRING, 1, "null")
	ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, zuser_title, IS_STRING, 1, "null")
	ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, zuser_vdjconf, IS_STRING, 1, "null")
ZEND_END_ARG_INFO()

PHP_METHOD(webview, OpenWindow)
{ 
	webview_handle* webview_php_obj = (webview_handle*)webview_from_obj(Z_OBJ_P(getThis()));

	zend_string *zuser_title = NULL;
	zend_string *zuser_html = NULL;
	zend_string *zuser_vdjconf = NULL;

	ZEND_PARSE_PARAMETERS_START(2, 3)
        Z_PARAM_STR(zuser_html)
		Z_PARAM_STR_OR_NULL(zuser_title)
		Z_PARAM_OPTIONAL
		Z_PARAM_STR_OR_NULL(zuser_vdjconf)
	ZEND_PARSE_PARAMETERS_END();

	zval retval;

	if (zend_eval_stringl(ZEND_STRL("ZMQContext::acquire();"), &retval, "example") == FAILURE) 
	{
		zend_throw_exception_ex(NULL, 1, "OnLoad: ZMQContext::acquire() function failed, php-zmq likely not installed\n");
		RETURN_THROWS();
	}

	if (Z_TYPE_P(&retval) == IS_OBJECT)
	{
		php_zmq_context_object* webview_context_obj = (php_zmq_context_object*)webview_context_from_obj(Z_OBJ_P(&retval));
		webview_php_obj->z_ctx = webview_context_obj->context->z_ctx;
	
	}else
	{
		zend_throw_exception_ex(NULL, 2, "OnLoad: ZMQContext::acquire() did not return valid ZMQContext context object\n");
		RETURN_THROWS();
	}

	zval_ptr_dtor(&retval);

	webview_php_obj->w = NULL;
	webview_php_obj->html = ZSTR_VAL(zuser_html);
	
	if(zuser_title)
	{
		webview_php_obj->title = ZSTR_VAL(zuser_title);
	
	}else
	{
		webview_php_obj->title = NULL;
	}

	if(zuser_vdjconf)
	{
		webview_php_obj->vdjconf = ZSTR_VAL(zuser_vdjconf);
	}else
	{
		webview_php_obj->vdjconf = NULL;
	}
	
	std::unique_lock<std::mutex> lck(mtx);

	webview_php_obj->hphp_wv_thread = CreateThread(NULL, 0, WebviewThread, webview_php_obj, 0, NULL); // create our thread
	
	cv.wait(lck);

	if(webview_php_obj->err != 0)
	{
		if(webview_php_obj->err == 1)
		{
			zend_throw_exception_ex(NULL, 3, "Error creating ZMQ zmq_jsevent socket: %s\n", zmq_strerror(zmq_errno()));
			RETURN_THROWS();

		}else if(webview_php_obj->err == 2)
		{
			zend_throw_exception_ex(NULL, 4, "Error connecting ZMQ zmq_jsevent: %s\n", zmq_strerror(zmq_errno()));
			RETURN_THROWS();

		}else
		{
			zend_throw_exception_ex(NULL, 5, "Native Webview could not be created");
			RETURN_THROWS();
		}
	
	}else
	{
		RETURN_TRUE;
	}
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_webview_set_html, 0, 0, 1)
	ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, zarg_html, IS_STRING, 1, "null")
ZEND_END_ARG_INFO()

PHP_METHOD(webview, set_html)
{
	webview_handle* webview_php_obj = (webview_handle*)webview_from_obj(Z_OBJ_P(getThis()));

	zend_string *zarg_html = NULL;

	ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(zarg_html)
	ZEND_PARSE_PARAMETERS_END();

	char *html = (char*)calloc(ZSTR_LEN(zarg_html)+1, 4);

	strncpy(html, ZSTR_VAL(zarg_html), ZSTR_LEN(zarg_html));	
 
	webview_set_html(*webview_php_obj->w, html);
}
 
ZEND_BEGIN_ARG_INFO_EX(arginfo_webview_navigate, 0, 0, 1)
	ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, zarg_url, IS_STRING, 1, "null")
ZEND_END_ARG_INFO()

PHP_METHOD(webview, navigate)
{
	webview_handle* webview_php_obj = (webview_handle*)webview_from_obj(Z_OBJ_P(getThis()));

	zend_string *zarg_url = NULL;

	ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(zarg_url)
	ZEND_PARSE_PARAMETERS_END();
 
	char *url = (char*)calloc(ZSTR_LEN(zarg_url)+1, 4);

	strncpy(url, ZSTR_VAL(zarg_url), ZSTR_LEN(zarg_url));

	webview_navigate(*webview_php_obj->w, url);
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_webview_send, 0, 0, 1)
	ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, zarg_string, IS_STRING, 1, "null")
ZEND_END_ARG_INFO()

PHP_METHOD(webview, send)
{
	webview_handle* webview_php_obj = (webview_handle*)webview_from_obj(Z_OBJ_P(getThis()));

	zend_string *zarg_string = NULL;

	ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(zarg_string)
	ZEND_PARSE_PARAMETERS_END();
 
	char *js = (char*)calloc(ZSTR_LEN(zarg_string)+1, 4);

	strncpy(js, ZSTR_VAL(zarg_string), ZSTR_LEN(zarg_string));
 
	webview_dispatch(*webview_php_obj->w, cb_js_eval, (void *)js);
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_webview_post_message, 0, 0, 1)
	ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, zarg_string, IS_STRING, 1, "null")
ZEND_END_ARG_INFO()

PHP_METHOD(webview, post_message)
{
	webview_handle* webview_php_obj = (webview_handle*)webview_from_obj(Z_OBJ_P(getThis()));

	zend_string *zarg_string = NULL;

	ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(zarg_string)
	ZEND_PARSE_PARAMETERS_END();
 
	char *msg = (char*)calloc(ZSTR_LEN(zarg_string)+1, 4);

	strncpy(msg, ZSTR_VAL(zarg_string), ZSTR_LEN(zarg_string));
 
	webview_dispatch(*webview_php_obj->w, cb_webview_post_web_message_as_string, (void *)msg);
}
 
ZEND_BEGIN_ARG_INFO_EX(arginfo_webview_hideWindow, 0, 0, 0)
ZEND_END_ARG_INFO()
 
PHP_METHOD(webview, hideWindow)
{
	webview_handle* webview_php_obj = (webview_handle*)webview_from_obj(Z_OBJ_P(getThis()));

	webview_show(*webview_php_obj->w, 0);
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_webview_showWindow, 0, 0, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(webview, showWindow)
{
	webview_handle* webview_php_obj = (webview_handle*)webview_from_obj(Z_OBJ_P(getThis()));

	webview_show(*webview_php_obj->w, 1);

} 

ZEND_BEGIN_ARG_INFO_EX(arginfo_webview_setSize, 0, 0, 2)
    ZEND_ARG_TYPE_INFO(0, zwindow_w, IS_LONG, 0)  
    ZEND_ARG_TYPE_INFO(0, zwindow_h, IS_LONG, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(webview, setSize)
{
	webview_handle* webview_php_obj = (webview_handle*)webview_from_obj(Z_OBJ_P(getThis()));

	zend_long zwindow_w;
	zend_long zwindow_h;
    	
	ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_LONG(zwindow_w)
		Z_PARAM_LONG(zwindow_h)
	ZEND_PARSE_PARAMETERS_END();

	webview_set_size(*webview_php_obj->w, zwindow_w, zwindow_h, 1 /*WEBVIEW_HINT_MIN*/);

	RETURN_NULL();
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_webview_fullscreen, 0, 0, 1)
	ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, is_fullscreen, _IS_BOOL, 0, "false")
ZEND_END_ARG_INFO()

PHP_METHOD(webview, fullscreen)
{
	webview_handle* webview_php_obj = (webview_handle*)webview_from_obj(Z_OBJ_P(getThis()));

	bool is_fullscreen = 0;
	ZEND_PARSE_PARAMETERS_START(1, 1)
       Z_PARAM_BOOL(is_fullscreen)
	ZEND_PARSE_PARAMETERS_END();	
	
	webview_fullscreen(*webview_php_obj->w, is_fullscreen);
} 

ZEND_BEGIN_ARG_INFO_EX(arginfo_webview_destroyWindow, 0, 0, 0)
ZEND_END_ARG_INFO()
 
PHP_METHOD(webview, destroyWindow)
{ 
	webview_handle* webview_php_obj = (webview_handle*)webview_from_obj(Z_OBJ_P(getThis()));

	webview_destroy_window(*webview_php_obj->w);

	if(webview_php_obj->zmq_jsevent != NULL)
	{
		zmq_close(webview_php_obj->zmq_jsevent);
	} 
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_webview_destruct, 0, 0, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(webview, destruct){

}  

static const zend_function_entry class_webview_methods[] = {
	ZEND_ME(webview, __construct, arginfo_webview___construct, ZEND_ACC_PUBLIC)
	ZEND_ME(webview, OpenWindow, arginfo_webview_OpenWindow, ZEND_ACC_PUBLIC)
	ZEND_ME(webview, set_html, arginfo_webview_set_html, ZEND_ACC_PUBLIC)
	ZEND_ME(webview, navigate, arginfo_webview_navigate, ZEND_ACC_PUBLIC)
	ZEND_ME(webview, send, arginfo_webview_send, ZEND_ACC_PUBLIC)
	ZEND_ME(webview, post_message, arginfo_webview_post_message, ZEND_ACC_PUBLIC)
	ZEND_ME(webview, hideWindow, arginfo_webview_hideWindow, ZEND_ACC_PUBLIC)
	ZEND_ME(webview, showWindow, arginfo_webview_showWindow, ZEND_ACC_PUBLIC)
	ZEND_ME(webview, setSize, arginfo_webview_setSize, ZEND_ACC_PUBLIC)
	ZEND_ME(webview, fullscreen, arginfo_webview_fullscreen, ZEND_ACC_PUBLIC)
	ZEND_ME(webview, destroyWindow, arginfo_webview_destroyWindow, ZEND_ACC_PUBLIC)
	ZEND_ME(webview, destruct, arginfo_webview_destruct, ZEND_ACC_PUBLIC)
	ZEND_FE_END
};   
  
static zend_class_entry *register_class_webview(void)
{
	zend_class_entry ce, *class_entry;

	INIT_CLASS_ENTRY(ce, "Webview\\WebView", class_webview_methods);
	class_entry = zend_register_internal_class_ex(&ce, NULL);

	return class_entry;
}

extern "C" {

	static const zend_function_entry ext_functions[] = {
		ZEND_FE_END
	};

	PHP_RINIT_FUNCTION(webview)
	{
	#if defined(ZTS) && defined(COMPILE_DL_WEBVIEW)
		ZEND_TSRMLS_CACHE_UPDATE();
	#endif

		return SUCCESS;
	}

	PHP_MINFO_FUNCTION(webview)
	{
		php_info_print_table_start();
		php_info_print_table_header(2, "webview support", "enabled");
		php_info_print_table_end();
	}

	PHP_MINIT_FUNCTION(webview)
	{
		webview_class = register_class_webview();
		webview_class->create_object = webview_create_object;

		memcpy(&webview_object_handlers, &std_object_handlers, sizeof(zend_object_handlers));
		webview_object_handlers.offset = XtOffsetOf(webview_handle, std);
		webview_object_handlers.free_obj = webview_free_obj;
		webview_object_handlers.dtor_obj = webview_destroy_object;
		webview_object_handlers.clone_obj = NULL;
		webview_object_handlers.compare = zend_objects_not_comparable;

		return SUCCESS;
	}


	zend_module_entry webview_module_entry = {
		STANDARD_MODULE_HEADER,
		"webview",					/* Extension name */
		NULL,						/* zend_function_entry */
		PHP_MINIT(webview),			/* PHP_MINIT - Module initialization */
		NULL,						/* PHP_MSHUTDOWN - Module shutdown */
		PHP_RINIT(webview),			/* PHP_RINIT - Request initialization */
		NULL,						/* PHP_RSHUTDOWN - Request shutdown */
		PHP_MINFO(webview),			/* PHP_MINFO - Module info */
		PHP_WEBVIEW_VERSION,		/* Version */
		STANDARD_MODULE_PROPERTIES
	};

	#ifdef COMPILE_DL_WEBVIEW
	# ifdef ZTS
	ZEND_TSRMLS_CACHE_DEFINE()
	# endif
	ZEND_GET_MODULE(webview)
	#endif
}

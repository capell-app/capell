@extends('errors::minimal')

@section('title', __('capell-frontend::errors.gone_title', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('code', '410')
@section('message', __('capell-frontend::errors.gone_message', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('headline', __('capell-frontend::errors.gone_headline', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('description', __('capell-frontend::errors.gone_description', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
